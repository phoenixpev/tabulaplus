<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Exports;

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\SelectCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportStatusManager;
use Tabula\Exports\XlsxChildColumn;
use Tabula\Exports\XlsxChildSheet;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\ImportPreviewService;
use Tabula\Imports\XlsxWorkbookReader;
use Tabula\Jobs\GenerateTableExportJob;
use Tabula\Jobs\ImportTableRowsJob;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Tests\TestCase;
use ZipArchive;

final class XlsxMultiSheetSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        SecMsOrdersTable::$importMode = ExecutionMode::Sync;
        SecMsOrdersTable::$throwAfterSave = false;

        parent::tearDown();
    }

    public function test_formula_injection_neutralized_across_all_sheets_lookups_and_error_csv(): void
    {
        $team = SecMsTeam::create(['name' => 'FormulaTeam', 'slug' => 'formula-team']);
        $prod = SecMsProduct::create(['team_id' => $team->id, 'sku' => 'SKU-SAFE', 'name' => '=HYPERLINK("http://evil")']);

        $order = SecMsOrder::create([
            'team_id' => $team->id,
            'order_number' => '=1+1',
            'notes' => '@SUM(A1:A2)',
            'flags' => ['-2+3'],
        ]);
        SecMsOrderItem::create([
            'team_id' => $team->id,
            'order_id' => $order->id,
            'product_id' => $prod->id,
            'quantity' => 1,
            'notes' => "+cmd|'/C calc'!A0",
        ]);

        Route::model('secTeam', SecMsTeam::class);
        Route::table('/sec-teams/{secTeam}/orders', SecMsOrdersTable::class)
            ->name('sec_teams.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        $res = $this->actingAs($user)->postJson('/sec-teams/formula-team/orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
        ])->assertOk();

        $xlsxPath = $this->writeTempXlsx($res->streamedContent());

        try {
            $sheets = $this->readAllSheets($xlsxPath);

            // Primary sheet cells neutralized.
            $this->assertSame("'=1+1", $sheets['Orders'][1][0]);
            $this->assertSame("'@SUM(A1:A2)", $sheets['Orders'][1][1]);

            // Child sheet parent key & child notes neutralized.
            $this->assertSame("'=1+1", $sheets['Rel_OrderItems'][1][0]);
            $this->assertSame("'+cmd|'/C calc'!A0", $sheets['Rel_OrderItems'][1][3]);

            // Matrix header and parent key neutralized.
            $this->assertSame("'-2+3", $sheets['Matrix_Flags'][0][1]);
            $this->assertSame("'=1+1", $sheets['Matrix_Flags'][1][0]);

            // Lookup label column neutralized.
            $this->assertSame("'=HYPERLINK(\"http://evil\")", $sheets['Ref_ProductSku'][1][1]);
        } finally {
            @unlink($xlsxPath);
        }

        // Uploaded invalid companion row containing formulas is neutralized in error CSV too.
        $badPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'notes', 'flags'],
                ['ORD-GOOD', 'ok', ''],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Notes'],
                ['ORD-GOOD', 'SKU-SAFE', -1, '=1+1'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/sec-teams/formula-team/orders/import/preview', [
                'file' => new UploadedFile($badPath, 'formula-err.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk();

            $errorCsvRes = $this->actingAs($user)->get((string) $preview->json('error_report_url'))->assertOk();
            $errorCsv = ltrim($errorCsvRes->streamedContent(), "\xEF\xBB\xBF");
            $this->assertStringContainsString("'=1+1", $errorCsv);
        } finally {
            @unlink($badPath);
        }
    }

    public function test_tenancy_isolation_on_lookups_parent_links_child_belongs_to_and_child_fill_scope(): void
    {
        $teamA = SecMsTeam::create(['name' => 'Alpha', 'slug' => 'alpha']);
        $teamB = SecMsTeam::create(['name' => 'Beta', 'slug' => 'beta']);

        $prodA = SecMsProduct::create(['team_id' => $teamA->id, 'sku' => 'SKU-ALPHA', 'name' => 'Alpha Prod']);
        $prodB = SecMsProduct::create(['team_id' => $teamB->id, 'sku' => 'SKU-BETA', 'name' => 'Beta Secret']);

        SecMsOrder::create(['team_id' => $teamA->id, 'order_number' => 'ORD-A1', 'notes' => 'Alpha']);
        $orderB = SecMsOrder::create(['team_id' => $teamB->id, 'order_number' => 'ORD-B1', 'notes' => 'Beta']);

        Route::model('secTeam', SecMsTeam::class);
        Route::table('/sec-teams/{secTeam}/orders', SecMsOrdersTable::class)
            ->name('sec_teams.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        // 1. Alpha template Ref_ProductSku NEVER exposes Beta's SKU-BETA.
        $tplRes = $this->actingAs($user)
            ->get('/sec-teams/alpha/orders/import/template?format=xlsx&layout=child_sheet')
            ->assertOk();
        $tplPath = $this->writeTempXlsx($tplRes->streamedContent());

        try {
            $sheets = $this->readAllSheets($tplPath);
            $skus = array_column(array_slice($sheets['Ref_ProductSku'], 1), 0);
            $this->assertContains('SKU-ALPHA', $skus);
            $this->assertNotContains('SKU-BETA', $skus);
        } finally {
            @unlink($tplPath);
        }

        // 2. Crafted Rel_OrderItems targeting Beta's ORD-B1 (even with allowExistingParentsInScope) AND Beta's SKU-BETA MUST fail.
        $crossTenantPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'notes', 'flags'],
                ['ORD-A1', 'Updated Alpha', ''],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Notes'],
                ['ORD-B1', 'SKU-ALPHA', 2, 'Cross-tenant parent attack'],
                ['ORD-A1', 'SKU-BETA', 1, 'Cross-tenant child FK attack'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/sec-teams/alpha/orders/import/preview', [
                'file' => new UploadedFile($crossTenantPath, 'cross-tenant.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk();

            $errors = $preview->json('errors');
            $messages = implode(' | ', array_column($errors, 'message'));
            $this->assertStringContainsString("Unknown parent key 'ORD-B1'", $messages);
            $this->assertStringContainsString("No matching Product found for 'SKU-BETA'", $messages);

            $this->actingAs($user)->postJson('/sec-teams/alpha/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertStatus(422);

            $this->assertCount(0, $orderB->fresh()->items()->get());
        } finally {
            @unlink($crossTenantPath);
        }

        // 3. Valid Alpha import inherits team_id into SecMsOrderItem via root/child fillScope automatically.
        $validAlphaPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'notes', 'flags'],
                ['ORD-A2', 'New Alpha', ''],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Notes'],
                ['ORD-A2', 'SKU-ALPHA', 3, 'Clean'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/sec-teams/alpha/orders/import/preview', [
                'file' => new UploadedFile($validAlphaPath, 'valid-alpha.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk()->assertJsonPath('invalid_rows', 0);

            $this->actingAs($user)->postJson('/sec-teams/alpha/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertOk();

            $createdOrder = SecMsOrder::query()->where('order_number', 'ORD-A2')->firstOrFail();
            $createdItem = $createdOrder->items()->firstOrFail();
            $this->assertSame($teamA->id, $createdItem->team_id);
            $this->assertSame($prodA->id, $createdItem->product_id);
        } finally {
            @unlink($validAlphaPath);
        }
    }

    public function test_zip_bomb_sheet_limit_and_cardinality_dos_guardrails(): void
    {
        $team = SecMsTeam::create(['name' => 'DosTeam', 'slug' => 'dos-team']);
        SecMsProduct::create(['team_id' => $team->id, 'sku' => 'SKU-1', 'name' => 'One']);

        Route::model('secTeam', SecMsTeam::class);
        Route::table('/sec-teams/{secTeam}/orders', SecMsOrdersTable::class)
            ->name('sec_teams.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        // 1. max_sheets guardrail (3 allowed, 5 supplied -> 422).
        config()->set('tabula.imports.xlsx.max_sheets', 3);
        $manySheetsPath = $this->writeWorkbookSheets([
            'Orders' => [['order_number', 'notes'], ['ORD-1', 'a']],
            'Extra1' => [['x']],
            'Extra2' => [['x']],
            'Extra3' => [['x']],
            'Extra4' => [['x']],
        ]);

        try {
            $this->actingAs($user)->postJson('/sec-teams/dos-team/orders/import/preview', [
                'file' => new UploadedFile($manySheetsPath, 'many-sheets.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['file']);
        } finally {
            @unlink($manySheetsPath);
        }

        config()->set('tabula.imports.xlsx.max_sheets', 20);

        // 2. max_child_rows guardrail.
        config()->set('tabula.imports.xlsx.max_child_rows', 2);
        $manyChildPath = $this->writeWorkbookSheets([
            'Orders' => [['order_number', 'notes'], ['ORD-1', 'a']],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Notes'],
                ['ORD-1', 'SKU-1', 1, '1'],
                ['ORD-1', 'SKU-1', 1, '2'],
                ['ORD-1', 'SKU-1', 1, '3'],
            ],
        ]);

        try {
            $this->actingAs($user)->postJson('/sec-teams/dos-team/orders/import/preview', [
                'file' => new UploadedFile($manyChildPath, 'many-child.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['file']);
        } finally {
            @unlink($manyChildPath);
        }

        config()->set('tabula.imports.xlsx.max_child_rows', 100000);

        // 3. max_matrix_cells guardrail.
        config()->set('tabula.imports.xlsx.max_matrix_cells', 3);
        $manyMatrixPath = $this->writeWorkbookSheets([
            'Orders' => [['order_number', 'notes'], ['ORD-1', 'a']],
            'Matrix_Flags' => [
                ['Order Number', 'fast', 'fragile'],
                ['ORD-1', 'Yes', 'No'],
                ['ORD-1', 'No', 'Yes'], // 4 option cells total > 3 limit
            ],
        ]);

        try {
            $this->actingAs($user)->postJson('/sec-teams/dos-team/orders/import/preview', [
                'file' => new UploadedFile($manyMatrixPath, 'many-matrix.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['file']);
        } finally {
            @unlink($manyMatrixPath);
        }

        config()->set('tabula.imports.xlsx.max_matrix_cells', 500000);

        // 4. Synthetic zip bomb (> 100:1 compression ratio) rejected before OpenSpout opens archive.
        config()->set('tabula.imports.xlsx.max_uncompressed_xml_bytes', 1500000);
        $base = tempnam(sys_get_temp_dir(), 'zipbomb_');
        $bombPath = $base.'.xlsx';
        @unlink($base);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($bombPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet>'.str_repeat('A', 2000000).'</worksheet>');
        $zip->close();

        try {
            $this->expectException(ValidationException::class);
            $this->app->make(XlsxWorkbookReader::class)->validateArchiveIntegrity($bombPath);
        } finally {
            @unlink($bombPath);
        }
    }

    public function test_queued_export_and_chunked_multi_sheet_import_parity_and_sheets_cleanup(): void
    {
        $team = SecMsTeam::create(['name' => 'QueuedTeam', 'slug' => 'queued-team']);
        $prod = SecMsProduct::create(['team_id' => $team->id, 'sku' => 'SKU-Q1', 'name' => 'Queued Product']);

        $existingExtOrder = SecMsOrder::create([
            'team_id' => $team->id,
            'order_number' => 'ORD-EXT-99',
            'notes' => 'External existing parent',
        ]);

        Route::model('secTeam', SecMsTeam::class);
        Route::table('/sec-teams/{secTeam}/orders', SecMsOrdersTable::class)
            ->name('sec_teams.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 42]);

        // 1. Queued multi-sheet import (5 Sheet 1 orders + Rel_OrderItems + 1 external DB parent order).
        SecMsOrdersTable::$importMode = ExecutionMode::Queued;

        $workbookPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'notes', 'flags'],
                ['ORD-Q1', 'One', ''],
                ['ORD-Q2', 'Two', ''],
                ['ORD-Q3', 'Three', ''],
                ['ORD-Q4', 'Four', ''],
                ['ORD-Q5', 'Five', ''],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Notes'],
                ['ORD-Q1', 'SKU-Q1', 2, 'Item 1'],
                ['ORD-Q3', 'SKU-Q1', 5, 'Item 3'],
                ['ORD-EXT-99', 'SKU-Q1', 9, 'External item'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/sec-teams/queued-team/orders/import/preview', [
                'file' => new UploadedFile($workbookPath, 'queued-ms.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk()->assertJsonPath('valid_rows', 5)->assertJsonPath('invalid_rows', 0);

            $token = (string) $preview->json('import_token');
            $mapping = $preview->json('detected_mapping');

            $previewService = $this->app->make(ImportPreviewService::class);
            $disk = $previewService->disk();
            $this->assertTrue(Storage::disk($disk)->exists($previewService->sheetsPayloadPath($token)));

            Queue::fake();

            $this->actingAs($user)->postJson('/sec-teams/queued-team/orders/import', [
                'import_token' => $token,
                'mapping' => $mapping,
                'skip_invalid_rows' => false,
            ])->assertStatus(202);

            $metaJson = (string) Storage::disk($disk)->get($previewService->metadataPath($token));
            $this->assertLessThan(2048, strlen($metaJson));
            $this->assertTrue(Storage::disk($disk)->exists($previewService->rowsPayloadPath($token)));
            // External parents preserved in -sheets.json until job completes.
            $this->assertTrue(Storage::disk($disk)->exists($previewService->sheetsPayloadPath($token)));

            $tableInstance = (new SecMsOrdersTable)->withRouteParams(['secTeam' => $team]);
            $req = Request::create('/sec-teams/queued-team/orders', 'POST');
            $req->setUserResolver(static fn () => $user);

            $job = new ImportTableRowsJob(
                importId: $token,
                executionContext: TableExecutionContext::capture(
                    $tableInstance,
                    $tableInstance->resolveConfig(),
                    new TableQueryState,
                    $req,
                    'user:42',
                ),
                mapping: $mapping,
                skipInvalidRows: false,
                chunkSize: 2,
            );

            $this->app->call([$job, 'handle']);

            // Both -rows.json and -sheets.json deleted cleanly after completion!
            $this->assertFalse(Storage::disk($disk)->exists($previewService->rowsPayloadPath($token)));
            $this->assertFalse(Storage::disk($disk)->exists($previewService->sheetsPayloadPath($token)));

            $this->assertSame(2, SecMsOrder::where('order_number', 'ORD-Q1')->firstOrFail()->items()->firstOrFail()->quantity);
            $this->assertSame(5, SecMsOrder::where('order_number', 'ORD-Q3')->firstOrFail()->items()->firstOrFail()->quantity);
            $this->assertSame(9, $existingExtOrder->fresh()->items()->firstOrFail()->quantity);
        } finally {
            @unlink($workbookPath);
        }

        // 2. Queued export parity via GenerateTableExportJob.
        $statusManager = $this->app->make(ExportStatusManager::class);
        $exportId = 'exp-queued-childsheet';
        $statusManager->put($exportId, [
            'export_id' => $exportId,
            'table_name' => 'orders',
            'owner_id' => 'user:42',
            'status' => 'pending',
            'format' => 'xlsx',
            'expires_at' => now()->addMinutes(10)->toIso8601String(),
        ]);

        $expReq = Request::create('/sec-teams/queued-team/orders', 'POST');
        $expReq->setUserResolver(static fn () => $user);
        $expTable = (new SecMsOrdersTable)->withRouteParams(['secTeam' => $team]);

        $expJob = new GenerateTableExportJob(
            exportId: $exportId,
            executionContext: TableExecutionContext::capture(
                $expTable,
                $expTable->resolveConfig(),
                new TableQueryState,
                $expReq,
                'user:42',
            ),
            format: 'xlsx',
            scope: 'filtered',
            columnKeys: ['order_number', 'notes', 'flags'],
            filename: 'queued-ms-export',
            xlsxLayout: 'child_sheet',
        );

        $this->app->call([$expJob, 'handle']);
        $expStatus = $statusManager->get($exportId);
        $this->assertSame('completed', $expStatus['status'] ?? null);

        $storedBytes = Storage::disk((string) $expStatus['disk'])->get((string) $expStatus['path']);
        $exportedPath = $this->writeTempXlsx((string) $storedBytes);

        try {
            $exportedSheets = $this->readAllSheets($exportedPath);
            $this->assertArrayHasKey('Orders', $exportedSheets);
            $this->assertArrayHasKey('Rel_OrderItems', $exportedSheets);
            $this->assertArrayHasKey('Ref_ProductSku', $exportedSheets);
        } finally {
            @unlink($exportedPath);
        }

        // 3. pruneExpired() cleans up expired *-sheets.json payloads alongside metadata & -rows.json,
        //    and terminal job failure cleans up -sheets.json immediately on manual failure.
        $previewService = $this->app->make(ImportPreviewService::class);
        $disk = $previewService->disk();

        $expiredId = 'expired-ms-session';
        $previewService->writeMetadata($disk, $expiredId, [
            'import_id' => $expiredId,
            'status' => 'preview',
            'expires_at' => now()->subMinutes(5)->toIso8601String(),
        ]);
        $previewService->writeRowsPayload($disk, $expiredId, [['order_number' => 'X']]);
        $previewService->writeSheetsPayload($disk, $expiredId, ['external_parents' => []]);

        $this->assertGreaterThanOrEqual(3, $previewService->pruneExpired());
        $this->assertFalse(Storage::disk($disk)->exists($previewService->sheetsPayloadPath($expiredId)));

        SecMsOrdersTable::$throwAfterSave = true;
        $failId = 'fail-ms-session';
        $previewService->writeMetadata($disk, $failId, [
            'import_id' => $failId,
            'status' => 'pending',
            'rows_payload_file' => true,
            'sheets_payload_file' => true,
            'next_offset' => 0,
            'expires_at' => now()->addMinutes(10)->toIso8601String(),
        ]);
        $previewService->writeRowsPayload($disk, $failId, [['order_number' => 'FAIL-ORD', 'notes' => 'boom']]);
        $previewService->writeSheetsPayload($disk, $failId, ['external_parents' => []]);

        $failReq = Request::create('/sec-teams/queued-team/orders', 'POST');
        $failReq->setUserResolver(static fn () => $user);
        $failJob = new ImportTableRowsJob(
            importId: $failId,
            executionContext: TableExecutionContext::capture(
                (new SecMsOrdersTable)->withRouteParams(['secTeam' => $team]),
                $expTable->resolveConfig(),
                new TableQueryState,
                $failReq,
                'user:42',
            ),
            mapping: [],
        );

        try {
            $this->app->call([$failJob, 'handle']);
            $this->fail('Expected RuntimeException during simulated failure.');
        } catch (RuntimeException) {
            $this->assertFalse(Storage::disk($disk)->exists($previewService->sheetsPayloadPath($failId)));
            $this->assertFalse(Storage::disk($disk)->exists($previewService->rowsPayloadPath($failId)));
        }
    }

    public function test_matrix_header_dos_guardrails_zero_data_rows_and_single_aggregated_rejected_header_row(): void
    {
        $team = SecMsTeam::create(['name' => 'MxDos', 'slug' => 'mx-dos']);

        Route::model('secTeam', SecMsTeam::class);
        Route::table('/sec-teams/{secTeam}/orders', SecMsOrdersTable::class)
            ->name('sec_teams.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        // 1. max_matrix_options enforced on row 1 even with 0 data rows.
        config()->set('tabula.exports.xlsx.max_matrix_options', 3);
        $overOptionsZeroRows = $this->writeWorkbookSheets([
            'Orders' => [['order_number', 'notes'], ['ORD-1', 'ok']],
            'Matrix_Flags' => [
                ['Order Number', 'opt1', 'opt2', 'opt3', 'opt4'],
            ],
        ]);

        try {
            $this->actingAs($user)->postJson('/sec-teams/mx-dos/orders/import/preview', [
                'file' => new UploadedFile($overOptionsZeroRows, 'mx-over-opts.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['file']);
        } finally {
            @unlink($overOptionsZeroRows);
        }

        config()->set('tabula.exports.xlsx.max_matrix_options', 100);

        // 2. max_matrix_cells enforced on row 1 option headers even when 0 data rows exist.
        config()->set('tabula.imports.xlsx.max_matrix_cells', 2);
        $overCellsZeroRows = $this->writeWorkbookSheets([
            'Orders' => [['order_number', 'notes'], ['ORD-1', 'ok']],
            'Matrix_Flags' => [
                ['Order Number', 'opt1', 'opt2', 'opt3'],
            ],
        ]);

        try {
            $this->actingAs($user)->postJson('/sec-teams/mx-dos/orders/import/preview', [
                'file' => new UploadedFile($overCellsZeroRows, 'mx-over-cells.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['file']);
        } finally {
            @unlink($overCellsZeroRows);
        }

        config()->set('tabula.imports.xlsx.max_matrix_cells', 500000);

        // 3. Multiple unknown Matrix option headers emit ONE aggregated rejected header row in error CSV (O(W), not O(W^2)).
        $multiBadHeaders = $this->writeWorkbookSheets([
            'Orders' => [['order_number', 'notes'], ['ORD-1', 'ok']],
            'Matrix_Flags' => [
                ['Order Number', 'fast', 'bogus_1', 'bogus_2', 'bogus_3'],
                ['ORD-1', 'Yes', 'No', 'No', 'No'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->postJson('/sec-teams/mx-dos/orders/import/preview', [
                'file' => new UploadedFile($multiBadHeaders, 'mx-multi-bad.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk()
                ->assertJsonPath('invalid_rows', 1)
                ->assertJsonPath('detected_sheets.1.invalid_rows', 1);

            $this->assertCount(3, $preview->json('errors'));

            $errorCsvRes = $this->actingAs($user)->get((string) $preview->json('error_report_url'))->assertOk();
            $errorCsv = ltrim($errorCsvRes->streamedContent(), "\xEF\xBB\xBF");
            $lines = array_values(array_filter(explode("\n", str_replace("\r\n", "\n", $errorCsv))));
            // 1 CSV header row + 1 aggregated rejected row for Matrix_Flags!Row 1.
            $this->assertCount(2, $lines);
            $this->assertStringContainsString('Matrix_Flags,1,', $lines[1]);
            $this->assertStringContainsString('bogus_1:', $lines[1]);
            $this->assertStringContainsString('bogus_2:', $lines[1]);
            $this->assertStringContainsString('bogus_3:', $lines[1]);
        } finally {
            @unlink($multiBadHeaders);
        }
    }

    public function test_closure_create_defaults_on_child_belongs_to_and_from_values_belongs_to_many(): void
    {
        $team = SecMsTeam::create(['name' => 'DefaultsTeam', 'slug' => 'defaults-team']);

        Route::model('secTeam', SecMsTeam::class);
        Route::table('/sec-defaults/{secTeam}/orders', SecMsCreateDefaultsOrdersTable::class)
            ->name('sec_defaults.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        $path = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'notes'],
                ['ORD-DEF-1', 'With defaults'],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Notes'],
                ['ORD-DEF-1', 'NEW-SKU-1', 4, 'Created product'],
            ],
            'Rel_Tags' => [
                ['Order Number', 'Tag'],
                ['ORD-DEF-1', 'new-tag-slug'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/sec-defaults/defaults-team/orders/import/preview', [
                'file' => new UploadedFile($path, 'defaults.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk()->assertJsonPath('invalid_rows', 0);

            $this->actingAs($user)->postJson('/sec-defaults/defaults-team/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertOk();

            $createdProd = SecMsProduct::where('sku', 'NEW-SKU-1')->firstOrFail();
            $this->assertSame($team->id, $createdProd->team_id);
            $this->assertSame('Auto: NEW-SKU-1 (qty 4)', $createdProd->name);

            $createdTag = SecMsTag::where('slug', 'new-tag-slug')->firstOrFail();
            $this->assertSame($team->id, $createdTag->team_id);
            $this->assertSame('Tag: new-tag-slug', $createdTag->name);

            $order = SecMsOrder::where('order_number', 'ORD-DEF-1')->firstOrFail();
            $this->assertSame([$createdProd->id], $order->items()->pluck('product_id')->all());
            $this->assertSame([$createdTag->id], $order->tags()->pluck('sec_ms_tags.id')->all());
        } finally {
            @unlink($path);
        }
    }

    public function test_skip_invalid_rows_preserves_existing_children_on_missing_parent_header_and_external_parent_failure(): void
    {
        $team = SecMsTeam::create(['name' => 'SkipPreserve', 'slug' => 'skip-preserve']);
        $prod = SecMsProduct::create(['team_id' => $team->id, 'sku' => 'SKU-KEEP', 'name' => 'Keep']);

        $primaryOrder = SecMsOrder::create(['team_id' => $team->id, 'order_number' => 'ORD-PRIM-1', 'notes' => 'Orig']);
        $primaryItem = SecMsOrderItem::create([
            'team_id' => $team->id,
            'order_id' => $primaryOrder->id,
            'product_id' => $prod->id,
            'quantity' => 10,
            'notes' => 'Must keep on broken Rel header',
        ]);

        $extBadOrder = SecMsOrder::create(['team_id' => $team->id, 'order_number' => 'ORD-EXT-BAD', 'notes' => 'Ext bad']);
        $extBadItem = SecMsOrderItem::create([
            'team_id' => $team->id,
            'order_id' => $extBadOrder->id,
            'product_id' => $prod->id,
            'quantity' => 7,
            'notes' => 'Must keep when sibling child row fails',
        ]);

        $extGoodOrder = SecMsOrder::create(['team_id' => $team->id, 'order_number' => 'ORD-EXT-GOOD', 'notes' => 'Ext good']);

        Route::model('secTeam', SecMsTeam::class);
        Route::table('/sec-teams/{secTeam}/orders', SecMsOrdersTable::class)
            ->name('sec_teams.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        // 1. Missing parent key header on Rel_OrderItems + skip_invalid_rows: true MUST NOT wipe ORD-PRIM-1 children.
        $badHeaderPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'notes'],
                ['ORD-PRIM-1', 'Updated parent only'],
            ],
            'Rel_OrderItems' => [
                ['WrongHeader', 'Product', 'Quantity', 'Notes'],
                ['ORD-PRIM-1', 'SKU-KEEP', 1, 'Ignored'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/sec-teams/skip-preserve/orders/import/preview', [
                'file' => new UploadedFile($badHeaderPath, 'bad-rel-header.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk()->assertJsonPath('invalid_rows', 1);

            $this->actingAs($user)->postJson('/sec-teams/skip-preserve/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => true,
            ])->assertOk();

            $this->assertSame('Updated parent only', $primaryOrder->fresh()->notes);
            $this->assertTrue(SecMsOrderItem::whereKey($primaryItem->id)->exists());
            $this->assertSame(10, $primaryItem->fresh()->quantity);
        } finally {
            @unlink($badHeaderPath);
        }

        // 2. External parent ORD-EXT-BAD has 1 valid + 1 invalid child row; skip_invalid_rows: true preserves ORD-EXT-BAD items while updating ORD-EXT-GOOD.
        $extPartialPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'notes'],
                ['ORD-PRIM-1', 'Keep'],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Notes'],
                ['ORD-PRIM-1', 'SKU-KEEP', 10, 'Still there'],
                ['ORD-EXT-BAD', 'SKU-KEEP', 99, 'Would be partial overwrite'],
                ['ORD-EXT-BAD', 'SKU-KEEP', -1, 'Invalid qty'],
                ['ORD-EXT-GOOD', 'SKU-KEEP', 3, 'Valid external child'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/sec-teams/skip-preserve/orders/import/preview', [
                'file' => new UploadedFile($extPartialPath, 'ext-partial.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk()->assertJsonPath('invalid_rows', 1);

            $this->actingAs($user)->postJson('/sec-teams/skip-preserve/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => true,
            ])->assertOk();

            $extBadItems = $extBadOrder->fresh()->items()->get();
            $this->assertCount(1, $extBadItems);
            $this->assertSame($extBadItem->id, $extBadItems[0]->id);
            $this->assertSame(7, $extBadItems[0]->quantity);

            $extGoodItems = $extGoodOrder->fresh()->items()->get();
            $this->assertCount(1, $extGoodItems);
            $this->assertSame(3, $extGoodItems[0]->quantity);
        } finally {
            @unlink($extPartialPath);
        }
    }

    public function test_sync_for_parent_enforces_root_fill_scope_precedence_and_protects_parent_fk_and_morph_type_on_upsert(): void
    {
        $teamA = SecMsTeam::create(['name' => 'TenantA', 'slug' => 'tenant-a']);
        $teamB = SecMsTeam::create(['name' => 'TenantB', 'slug' => 'tenant-b']);

        $prodA = SecMsProduct::create(['team_id' => $teamA->id, 'sku' => 'SKU-A', 'name' => 'Prod A']);
        $prodA2 = SecMsProduct::create(['team_id' => $teamA->id, 'sku' => 'SKU-A2', 'name' => 'Prod A2']);
        $orderA = SecMsOrder::create(['team_id' => $teamA->id, 'order_number' => 'ORD-T1', 'notes' => 'Tenant A order']);
        $otherOrderB = SecMsOrder::create(['team_id' => $teamB->id, 'order_number' => 'ORD-OTHER-B', 'notes' => 'Victim']);

        $existingItem = SecMsOrderItem::create([
            'team_id' => $teamA->id,
            'order_id' => $orderA->id,
            'product_id' => $prodA->id,
            'quantity' => 1,
            'notes' => 'Existing item',
        ]);
        $existingNote = SecMsOrderNote::create([
            'team_id' => $teamA->id,
            'noteable_type' => SecMsOrder::class,
            'noteable_id' => $orderA->id,
            'code' => 'N1',
            'body' => 'Original body',
        ]);

        Route::model('secTeam', SecMsTeam::class);
        Route::table('/sec-upsert/{secTeam}/orders', SecMsTamperUpsertOrdersTable::class)
            ->name('sec_upsert.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        $tamperPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'notes'],
                ['ORD-T1', 'Updated'],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'team_id', 'order_id'],
                ['ORD-T1', 'SKU-A', 8, $teamB->id, $otherOrderB->id],
                ['ORD-T1', 'SKU-A2', 3, $teamB->id, $otherOrderB->id],
            ],
            'Rel_Notes' => [
                ['Order Number', 'Code', 'Body', 'team_id', 'noteable_id', 'noteable_type'],
                ['ORD-T1', 'N1', 'Tampered body', $teamB->id, $otherOrderB->id, 'App\\Models\\EvilTarget'],
                ['ORD-T1', 'N2', 'Inserted body', $teamB->id, $otherOrderB->id, 'App\\Models\\EvilTarget'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/sec-upsert/tenant-a/orders/import/preview', [
                'file' => new UploadedFile($tamperPath, 'tamper.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk()->assertJsonPath('invalid_rows', 0);

            $this->actingAs($user)->postJson('/sec-upsert/tenant-a/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertOk();

            $reloadedItem = $existingItem->fresh();
            $this->assertSame(8, $reloadedItem->quantity);
            $this->assertSame($teamA->id, $reloadedItem->team_id);
            $this->assertSame($orderA->id, $reloadedItem->order_id);

            $insertedItem = $orderA->fresh()->items()->where('product_id', $prodA2->id)->firstOrFail();
            $this->assertSame(3, $insertedItem->quantity);
            $this->assertSame($teamA->id, $insertedItem->team_id);
            $this->assertSame($orderA->id, $insertedItem->order_id);

            $reloadedNote = $existingNote->fresh();
            $this->assertSame('Tampered body', $reloadedNote->body);
            $this->assertSame($teamA->id, $reloadedNote->team_id);
            $this->assertSame($orderA->id, $reloadedNote->noteable_id);
            $this->assertSame(SecMsOrder::class, $reloadedNote->noteable_type);

            $insertedNote = $orderA->fresh()->notesList()->where('code', 'N2')->firstOrFail();
            $this->assertSame('Inserted body', $insertedNote->body);
            $this->assertSame($teamA->id, $insertedNote->team_id);
            $this->assertSame($orderA->id, $insertedNote->noteable_id);
            $this->assertSame(SecMsOrder::class, $insertedNote->noteable_type);
        } finally {
            @unlink($tamperPath);
        }
    }

    public function test_empty_lookup_options_closure_authoritatively_blocks_unscoped_fallthrough(): void
    {
        $team = SecMsTeam::create(['name' => 'EmptyOpt', 'slug' => 'empty-opt']);
        $otherTeam = SecMsTeam::create(['name' => 'LeakTeam', 'slug' => 'leak-team']);
        SecMsProduct::create(['team_id' => $otherTeam->id, 'sku' => 'LEAK-SKU', 'name' => 'Leaked']);
        SecMsTag::create(['team_id' => $otherTeam->id, 'slug' => 'leak-tag', 'name' => 'Leak Tag']);
        SecMsOrder::create(['team_id' => $team->id, 'order_number' => 'ORD-E1', 'notes' => 'Empty tenant']);

        // 1. XlsxLookupSheet::resolveForImportColumns() emits empty sheet instead of falling through.
        $impCol = ImportColumn::make('tags')
            ->lookupOptions(static fn (): array => [])
            ->belongsToMany('tags', SecMsTag::class, 'slug');
        $displayCol = TextColumn::make('tags')
            ->component(SelectCell::make()->multiple()->options(['leak-display' => 'Leak Display']));

        $resolvedLookups = XlsxLookupSheet::resolveForImportColumns(
            importColumns: [$impCol],
            displayColumns: [$displayCol],
            explicitSheets: [],
            request: Request::create('/'),
            includeAutoLookups: true,
        );
        $this->assertCount(1, $resolvedLookups);
        $this->assertSame([], $resolvedLookups[0]->rows);

        // 2. XlsxChildColumn::resolveLookupSheet() emits empty sheet instead of falling through to unscoped belongsTo.
        $childCol = XlsxChildColumn::make('product_sku', 'Product')
            ->lookupOptions(static fn (): array => [])
            ->belongsTo(SecMsProduct::class, 'sku', 'product_id');

        $childLookup = $childCol->resolveLookupSheet(Request::create('/'));
        $this->assertInstanceOf(XlsxLookupSheet::class, $childLookup);
        $this->assertSame([], $childLookup->rows);

        // 3. Matrix import rejects option headers when ImportColumn::lookupOptions() returns [] (no fallback to SelectCell/belongsToMany).
        Route::model('secTeam', SecMsTeam::class);
        Route::table('/sec-empty-mx/{secTeam}/orders', SecMsEmptyMatrixOptionsTable::class)
            ->name('sec_empty_mx.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);
        $matrixAttempt = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'flags'],
                ['ORD-E1', ''],
            ],
            'Matrix_Flags' => [
                ['Order Number', 'fast'],
                ['ORD-E1', 'Yes'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/sec-empty-mx/empty-opt/orders/import/preview', [
                'file' => new UploadedFile($matrixAttempt, 'empty-mx.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk();

            $errors = $preview->json('errors');
            $this->assertNotEmpty($errors);
            $this->assertSame("Unknown Flags option 'fast'.", $errors[0]['message']);
        } finally {
            @unlink($matrixAttempt);
        }
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('sec_ms_order_notes');
        Schema::dropIfExists('sec_ms_order_tag');
        Schema::dropIfExists('sec_ms_tags');
        Schema::dropIfExists('sec_ms_order_items');
        Schema::dropIfExists('sec_ms_orders');
        Schema::dropIfExists('sec_ms_products');
        Schema::dropIfExists('sec_ms_teams');

        Schema::create('sec_ms_teams', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('sec_ms_products', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('sec_ms_teams')->cascadeOnDelete();
            $table->string('sku');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('sec_ms_orders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('sec_ms_teams')->cascadeOnDelete();
            $table->string('order_number');
            $table->string('notes')->nullable();
            $table->json('flags')->nullable();
            $table->timestamps();
        });

        Schema::create('sec_ms_order_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('sec_ms_teams')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('sec_ms_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('sec_ms_products')->cascadeOnDelete();
            $table->integer('quantity')->default(1);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('sec_ms_tags', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('sec_ms_teams')->cascadeOnDelete();
            $table->string('slug');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('sec_ms_order_tag', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('sec_ms_orders')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('sec_ms_tags')->cascadeOnDelete();
        });

        Schema::create('sec_ms_order_notes', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('sec_ms_teams')->cascadeOnDelete();
            $table->string('noteable_type');
            $table->unsignedBigInteger('noteable_id');
            $table->string('code');
            $table->string('body')->nullable();
            $table->timestamps();
        });
    }

    private function writeTempXlsx(string $bytes): string
    {
        $base = tempnam(sys_get_temp_dir(), 'sec_xlsx_');
        $path = $base.'.xlsx';
        @unlink($base);
        file_put_contents($path, $bytes);

        return $path;
    }

    /**
     * @param  array<string, list<list<scalar|null>>>  $sheetsData
     */
    private function writeWorkbookSheets(array $sheetsData): string
    {
        $base = tempnam(sys_get_temp_dir(), 'sec_edit_');
        $path = $base.'.xlsx';
        @unlink($base);

        $writer = new Writer;
        $writer->openToFile($path);
        $first = true;

        foreach ($sheetsData as $name => $rows) {
            if ($first) {
                $sheet = $writer->getCurrentSheet();
                $first = false;
            } else {
                $sheet = $writer->addNewSheetAndMakeItCurrent();
            }

            $sheet->setName($name);

            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }
        }

        $writer->close();

        return $path;
    }

    /**
     * @return array<string, list<list<string>>>
     */
    private function readAllSheets(string $xlsxPath): array
    {
        $reader = new Reader;
        $reader->open($xlsxPath);
        $result = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];

                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map(
                        static fn (mixed $v): string => is_scalar($v) ? (string) $v : '',
                        $row->toArray(),
                    );
                }

                $result[$sheet->getName()] = $rows;
            }
        } finally {
            $reader->close();
        }

        return $result;
    }
}

final class SecMsTeam extends Model
{
    protected $table = 'sec_ms_teams';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}

final class SecMsProduct extends Model
{
    protected $table = 'sec_ms_products';

    protected $guarded = [];
}

final class SecMsOrder extends Model
{
    protected $table = 'sec_ms_orders';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'flags' => 'array',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(SecMsOrderItem::class, 'order_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(SecMsTag::class, 'sec_ms_order_tag', 'order_id', 'tag_id');
    }

    public function notesList(): MorphMany
    {
        return $this->morphMany(SecMsOrderNote::class, 'noteable');
    }
}

final class SecMsTag extends Model
{
    protected $table = 'sec_ms_tags';

    protected $guarded = [];
}

final class SecMsOrderNote extends Model
{
    protected $table = 'sec_ms_order_notes';

    protected $guarded = [];
}

final class SecMsOrderItem extends Model
{
    protected $table = 'sec_ms_order_items';

    protected $guarded = [];

    public function product(): BelongsTo
    {
        return $this->belongsTo(SecMsProduct::class, 'product_id');
    }
}

final class SecMsOrdersTable extends AbstractTable
{
    public static ExecutionMode $importMode = ExecutionMode::Sync;

    public static bool $throwAfterSave = false;

    public function name(): string
    {
        return 'orders';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('secTeam');

        return SecMsOrder::query()
            ->when($team instanceof SecMsTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
            TextColumn::make('notes', 'Notes'),
            TextColumn::make('flags', 'Flags')
                ->component(SelectCell::make()->multiple()->options([
                    '-2+3' => 'Minus Flag',
                    'fast' => 'Fast',
                    'fragile' => 'Fragile',
                ]))
                ->exportMatrix(sheetName: 'Matrix_Flags'),
        ];
    }

    public function export(): ?ExportConfig
    {
        $team = $this->context()->route('secTeam');
        $teamId = $team instanceof SecMsTeam ? $team->id : 0;

        return ExportConfig::make()
            ->formats(['xlsx'])
            ->multiSelectMode(XlsxMultiSelectMode::ChildSheet)
            ->allowMultiSelectModeSelection([XlsxMultiSelectMode::ChildSheet, XlsxMultiSelectMode::Delimited])
            ->childSheet($this->buildChildSheet($teamId));
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('secTeam');
        $teamId = $team instanceof SecMsTeam ? $team->id : 0;

        $cfg = ImportConfig::make()
            ->formats(['xlsx'])
            ->mode(self::$importMode)
            ->parentKey('order_number')
            ->upsertBy('order_number')
            ->fillScope(['team_id' => $teamId])
            ->multiSelectMode(XlsxMultiSelectMode::ChildSheet)
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('notes'),
                ImportColumn::make('flags')
                    ->matrix(sheetName: 'Matrix_Flags')
                    ->lookupOptions(['fast', 'fragile', '-2+3']),
            ])
            ->childSheet($this->buildChildSheet($teamId))
            ->lookupSheet(XlsxLookupSheet::make('product_sku', 'Ref_ProductSku', []));

        if (self::$throwAfterSave) {
            $cfg->handleRow(static function (): never {
                throw new RuntimeException('Simulated chunk worker crash');
            });
        }

        return $cfg;
    }

    private function buildChildSheet(int $teamId): XlsxChildSheet
    {
        return XlsxChildSheet::make('items', 'items', 'Rel_OrderItems')
            ->parentKey('order_number', 'Order Number')
            ->allowExistingParentsInScope()
            ->syncMode('replace')
            ->columns([
                XlsxChildColumn::make('product_sku', 'Product')
                    ->required()
                    ->belongsTo(
                        SecMsProduct::class,
                        'sku',
                        'product_id',
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                        lookupLabelColumn: 'name',
                    ),
                XlsxChildColumn::make('quantity', 'Quantity')
                    ->required()
                    ->rules(['integer', 'min:1']),
                XlsxChildColumn::make('notes', 'Notes')->nullable(),
            ]);
    }
}

final class SecMsCreateDefaultsOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'orders';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('secTeam');

        return SecMsOrder::query()
            ->when($team instanceof SecMsTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
            TextColumn::make('notes', 'Notes'),
        ];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('secTeam');
        $teamId = $team instanceof SecMsTeam ? $team->id : 0;

        return ImportConfig::make()
            ->formats(['xlsx'])
            ->parentKey('order_number')
            ->upsertBy('order_number')
            ->fillScope(['team_id' => $teamId])
            ->multiSelectMode(XlsxMultiSelectMode::ChildSheet)
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('notes'),
                ImportColumn::make('tags')->belongsToMany(
                    'tags',
                    SecMsTag::class,
                    'slug',
                    createIfMissing: true,
                    scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                    createDefaults: static fn (mixed $value, Request $request): array => [
                        'team_id' => $teamId,
                        'name' => 'Tag: '.(is_scalar($value) ? (string) $value : ''),
                    ],
                ),
            ])
            ->childSheet(
                XlsxChildSheet::make('items', 'items', 'Rel_OrderItems')
                    ->parentKey('order_number', 'Order Number')
                    ->syncMode('replace')
                    ->columns([
                        XlsxChildColumn::make('product_sku', 'Product')
                            ->required()
                            ->belongsTo(
                                SecMsProduct::class,
                                'sku',
                                'product_id',
                                createIfMissing: true,
                                scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                                createDefaults: static fn (mixed $value, array $row, Request $request): array => [
                                    'team_id' => $teamId,
                                    'name' => 'Auto: '.(is_scalar($value) ? (string) $value : '').' (qty '.(is_scalar($row['quantity'] ?? null) ? (string) $row['quantity'] : '0').')',
                                ],
                            ),
                        XlsxChildColumn::make('quantity', 'Quantity')->required()->rules(['integer', 'min:1']),
                        XlsxChildColumn::make('notes', 'Notes')->nullable(),
                    ]),
            )
            ->childSheet(XlsxChildSheet::fromValues('tags', 'tags', 'tag', 'Rel_Tags'));
    }
}

final class SecMsTamperUpsertOrdersTable extends AbstractTable
{
    public function name(): string
    {
        return 'orders';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('secTeam');

        return SecMsOrder::query()
            ->when($team instanceof SecMsTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
            TextColumn::make('notes', 'Notes'),
        ];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('secTeam');
        $teamId = $team instanceof SecMsTeam ? $team->id : 0;

        return ImportConfig::make()
            ->formats(['xlsx'])
            ->parentKey('order_number')
            ->upsertBy('order_number')
            ->fillScope(['team_id' => $teamId])
            ->multiSelectMode(XlsxMultiSelectMode::ChildSheet)
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('notes'),
            ])
            ->childSheet(
                XlsxChildSheet::make('items', 'items', 'Rel_OrderItems')
                    ->parentKey('order_number', 'Order Number')
                    ->syncMode('upsert')
                    ->upsertBy('product_sku')
                    ->pruneMissing(false)
                    ->columns([
                        XlsxChildColumn::make('product_sku', 'Product')
                            ->required()
                            ->belongsTo(
                                SecMsProduct::class,
                                'sku',
                                'product_id',
                                scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                            ),
                        XlsxChildColumn::make('quantity', 'Quantity')->required()->rules(['integer', 'min:1']),
                        XlsxChildColumn::make('team_id', 'team_id')->nullable(),
                        XlsxChildColumn::make('order_id', 'order_id')->nullable(),
                    ]),
            )
            ->childSheet(
                XlsxChildSheet::make('notes_list', 'notesList', 'Rel_Notes')
                    ->parentKey('order_number', 'Order Number')
                    ->syncMode('upsert')
                    ->upsertBy('code')
                    ->pruneMissing(false)
                    ->columns([
                        XlsxChildColumn::make('code', 'Code')->required(),
                        XlsxChildColumn::make('body', 'Body')->nullable(),
                        XlsxChildColumn::make('team_id', 'team_id')->nullable(),
                        XlsxChildColumn::make('noteable_id', 'noteable_id')->nullable(),
                        XlsxChildColumn::make('noteable_type', 'noteable_type')->nullable(),
                    ]),
            );
    }
}

final class SecMsEmptyMatrixOptionsTable extends AbstractTable
{
    public function name(): string
    {
        return 'orders';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('secTeam');

        return SecMsOrder::query()
            ->when($team instanceof SecMsTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
            TextColumn::make('flags', 'Flags')
                ->component(SelectCell::make()->multiple()->options([
                    'fast' => 'Fast',
                    'fragile' => 'Fragile',
                ])),
        ];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('secTeam');
        $teamId = $team instanceof SecMsTeam ? $team->id : 0;

        return ImportConfig::make()
            ->formats(['xlsx'])
            ->parentKey('order_number')
            ->upsertBy('order_number')
            ->fillScope(['team_id' => $teamId])
            ->multiSelectMode(XlsxMultiSelectMode::Matrix)
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('flags')
                    ->matrix(sheetName: 'Matrix_Flags')
                    ->lookupOptions(static fn (): array => [])
                    ->belongsToMany('tags', SecMsTag::class, 'slug'),
            ]);
    }
}
