<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Exports;

use DOMDocument;
use DOMXPath;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Components\Cells\SelectCell;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\XlsxChildColumn;
use Tabula\Exports\XlsxChildSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\Tests\TestCase;
use ZipArchive;

final class XlsxChildSheetRoundTripTest extends TestCase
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
        CsRtOrdersTable::$syncMode = 'replace';
        CsRtOrdersTable::$upsertBy = ['product_sku'];
        CsRtOrdersTable::$pruneMissing = true;
        CsRtOrdersTable::$allowExistingParents = false;
        CsRtOrdersTable::$csvFallback = 'delimited';

        parent::tearDown();
    }

    public function test_child_sheet_export_ooxml_validation_and_replace_round_trip(): void
    {
        $team = CsRtTeam::create(['name' => 'Acme', 'slug' => 'acme']);
        $skuA = CsRtProduct::create(['team_id' => $team->id, 'sku' => 'WIDGET-A', 'name' => 'Widget A']);
        $skuB = CsRtProduct::create(['team_id' => $team->id, 'sku' => 'GADGET-B', 'name' => 'Gadget B']);
        $skuC = CsRtProduct::create(['team_id' => $team->id, 'sku' => 'CABLE-C', 'name' => 'Cable C']);

        $order1 = CsRtOrder::create(['team_id' => $team->id, 'order_number' => 'ORD-1001', 'status' => 'pending', 'notes' => 'Priority']);
        CsRtOrderItem::create(['team_id' => $team->id, 'order_id' => $order1->id, 'product_id' => $skuA->id, 'quantity' => 2, 'unit_price_cents' => 1500, 'notes' => 'Gift wrap']);
        CsRtOrderItem::create(['team_id' => $team->id, 'order_id' => $order1->id, 'product_id' => $skuB->id, 'quantity' => 1, 'unit_price_cents' => 2500, 'notes' => null]);

        $order2 = CsRtOrder::create(['team_id' => $team->id, 'order_number' => 'ORD-1002', 'status' => 'paid', 'notes' => 'Standard']);
        CsRtOrderItem::create(['team_id' => $team->id, 'order_id' => $order2->id, 'product_id' => $skuC->id, 'quantity' => 4, 'unit_price_cents' => 500, 'notes' => 'Bulk']);

        Route::model('csTeam', CsRtTeam::class);
        Route::table('/cs-teams/{csTeam}/orders', CsRtOrdersTable::class)
            ->name('cs_teams.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        // Verify Export & Import schemas expose child_sheet layout option and companion metadata.
        $tableInstance = (new CsRtOrdersTable)->withRouteParams(['csTeam' => $team]);
        $expSchema = $tableInstance->export()?->toSchema();
        $impSchema = $tableInstance->import()?->toSchema();
        $this->assertSame('child_sheet', $expSchema['default_xlsx_layout'] ?? null);
        $this->assertSame('child_sheet', $impSchema['default_xlsx_layout'] ?? null);
        $this->assertSame('Rel_OrderItems', $impSchema['companion_sheets'][0]['sheet_name'] ?? null);
        $this->assertSame('child', $impSchema['companion_sheets'][0]['role'] ?? null);

        // 1. Export multi-sheet XLSX.
        $exportRes = $this->actingAs($user)->postJson('/cs-teams/acme/orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
        ])->assertOk();

        $xlsxPath = $this->writeTempXlsx($exportRes->streamedContent());

        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($xlsxPath) === true);

            try {
                $workbookXml = (string) $zip->getFromName('xl/workbook.xml');
                $this->assertSame(['Orders', 'Rel_OrderItems', 'Ref_ProductSku', 'Ref_Status'], $this->extractWorkbookSheetNames($workbookXml));

                $sheet1Xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
                $sheet2Xml = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
                $this->assertStringNotContainsString('showDropDown', $sheet1Xml);
                $this->assertStringNotContainsString('showDropDown', $sheet2Xml);

                // Sheet 1 has frozen header pane & autoFilter.
                $xpath1 = $this->createXPath($sheet1Xml);
                $this->assertNotNull($xpath1->query('//s:sheetViews/s:sheetView/s:pane[@state="frozen"][@ySplit="1"]')->item(0));
                $this->assertNotNull($xpath1->query('//s:autoFilter')->item(0));

                // Sheet 2 (Rel_OrderItems) has frozen header, autoFilter, parent key dropdown to Orders!A, and child SKU dropdown to Ref_ProductSku!A.
                $xpath2 = $this->createXPath($sheet2Xml);
                $this->assertNotNull($xpath2->query('//s:sheetViews/s:sheetView/s:pane[@state="frozen"][@ySplit="1"]')->item(0));
                $this->assertNotNull($xpath2->query('//s:autoFilter[@ref="A1:E4"]')->item(0));

                $parentDv = $xpath2->query('//s:dataValidation[@sqref="A2:A1001"]')->item(0);
                $this->assertNotNull($parentDv);
                $this->assertSame('stop', $parentDv->attributes?->getNamedItem('errorStyle')?->nodeValue);
                $this->assertSame("'Orders'!\$A\$2:\$A\$1001", $xpath2->query('s:formula1', $parentDv)->item(0)?->textContent);

                $skuDv = $xpath2->query('//s:dataValidation[@sqref="B2:B1001"]')->item(0);
                $this->assertNotNull($skuDv);
                $this->assertSame('stop', $skuDv->attributes?->getNamedItem('errorStyle')?->nodeValue);
                $this->assertSame("'Ref_ProductSku'!\$A\$2:\$A\$4", $xpath2->query('s:formula1', $skuDv)->item(0)?->textContent);
            } finally {
                $zip->close();
            }

            // 2. Edit workbook for replace round-trip:
            // - ORD-1001: keep item 1 with qty=5, remove item 2, add CABLE-C qty=3
            // - ORD-1002: remove ALL items from Rel_OrderItems (must clear existing items when Rel_OrderItems is present!)
            $sheets = $this->readAllSheets($xlsxPath);
            $editedPath = $this->writeWorkbookSheets([
                'Orders' => $sheets['Orders'],
                'Rel_OrderItems' => [
                    $sheets['Rel_OrderItems'][0],
                    ['ORD-1001', 'WIDGET-A', 5, 1500, 'Updated qty'],
                    ['ORD-1001', 'CABLE-C', 3, 500, 'Added line'],
                ],
                'Ref_Status' => $sheets['Ref_Status'],
                'Ref_ProductSku' => $sheets['Ref_ProductSku'],
            ]);

            try {
                $upload = new UploadedFile($editedPath, 'replace.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

                $preview = $this->actingAs($user)->post('/cs-teams/acme/orders/import/preview', [
                    'file' => $upload,
                ])->assertOk();

                $preview->assertJsonPath('valid_rows', 2)
                    ->assertJsonPath('invalid_rows', 0)
                    ->assertJsonPath('detected_layout', 'child_sheet')
                    ->assertJsonPath('detected_sheets.0.role', 'primary')
                    ->assertJsonPath('detected_sheets.1.name', 'Rel_OrderItems')
                    ->assertJsonPath('detected_sheets.1.role', 'child')
                    ->assertJsonPath('detected_sheets.1.valid_rows', 2)
                    ->assertJsonPath('detected_sheets.2.role', 'lookup');

                $this->actingAs($user)->postJson('/cs-teams/acme/orders/import', [
                    'import_token' => $preview->json('import_token'),
                    'mapping' => $preview->json('detected_mapping'),
                    'skip_invalid_rows' => false,
                ])->assertOk()->assertJsonPath('updated', 2);

                $items1 = $order1->fresh()->items()->orderBy('id')->get();
                $this->assertCount(2, $items1);
                $this->assertSame([$skuA->id, $skuC->id], $items1->pluck('product_id')->all());
                $this->assertSame([5, 3], $items1->pluck('quantity')->all());
                $this->assertSame(['Updated qty', 'Added line'], $items1->pluck('notes')->all());

                // ORD-1002 had 0 rows in Rel_OrderItems -> cleared to 0.
                $this->assertCount(0, $order2->fresh()->items()->get());
            } finally {
                @unlink($editedPath);
            }
        } finally {
            @unlink($xlsxPath);
        }

        // 3. Uploading single-sheet CSV without Rel_OrderItems must NOT wipe ORD-1001 items.
        $csvFile = UploadedFile::fake()->createWithContent('single.csv', "order_number,status,notes\nORD-1001,paid,Keep children\n");
        $csvPreview = $this->actingAs($user)->postJson('/cs-teams/acme/orders/import/preview', [
            'file' => $csvFile,
        ])->assertOk();
        $this->actingAs($user)->postJson('/cs-teams/acme/orders/import', [
            'import_token' => $csvPreview->json('import_token'),
            'mapping' => $csvPreview->json('detected_mapping'),
            'skip_invalid_rows' => false,
        ])->assertOk();
        $this->assertCount(2, $order1->fresh()->items()->get());
    }

    public function test_child_sheet_append_and_upsert_sync_modes_with_and_without_prune_missing(): void
    {
        $team = CsRtTeam::create(['name' => 'UpsertTeam', 'slug' => 'upsert-team']);
        $skuA = CsRtProduct::create(['team_id' => $team->id, 'sku' => 'WIDGET-A', 'name' => 'Widget A']);
        $skuB = CsRtProduct::create(['team_id' => $team->id, 'sku' => 'GADGET-B', 'name' => 'Gadget B']);
        $skuC = CsRtProduct::create(['team_id' => $team->id, 'sku' => 'CABLE-C', 'name' => 'Cable C']);

        $order = CsRtOrder::create(['team_id' => $team->id, 'order_number' => 'ORD-UP1', 'status' => 'pending', 'notes' => 'Base']);
        $origItemA = CsRtOrderItem::create(['team_id' => $team->id, 'order_id' => $order->id, 'product_id' => $skuA->id, 'quantity' => 1, 'unit_price_cents' => 1000, 'notes' => 'Orig A']);
        $origItemB = CsRtOrderItem::create(['team_id' => $team->id, 'order_id' => $order->id, 'product_id' => $skuB->id, 'quantity' => 2, 'unit_price_cents' => 2000, 'notes' => 'Orig B']);

        Route::model('csTeam', CsRtTeam::class);
        Route::table('/cs-teams/{csTeam}/orders', CsRtOrdersTable::class)
            ->name('cs_teams.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        // 1. Append mode: adds CABLE-C while preserving origItemA and origItemB untouched.
        CsRtOrdersTable::$syncMode = 'append';
        $appendPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'status', 'notes'],
                ['ORD-UP1', 'pending', 'Appended'],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Unit Price (cents)', 'Notes'],
                ['ORD-UP1', 'CABLE-C', 6, 400, 'Appended item'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/cs-teams/upsert-team/orders/import/preview', [
                'file' => new UploadedFile($appendPath, 'append.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk();

            $this->actingAs($user)->postJson('/cs-teams/upsert-team/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertOk();

            $this->assertCount(3, $order->fresh()->items()->get());
        } finally {
            @unlink($appendPath);
        }

        // 2. Upsert + pruneMissing(false): updates WIDGET-A in place (same ID!), inserts/keeps others.
        CsRtOrdersTable::$syncMode = 'upsert';
        CsRtOrdersTable::$pruneMissing = false;

        $upsertRetainPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'status', 'notes'],
                ['ORD-UP1', 'paid', 'Upsert keep'],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Unit Price (cents)', 'Notes'],
                ['ORD-UP1', 'WIDGET-A', 9, 1200, 'Updated in place'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/cs-teams/upsert-team/orders/import/preview', [
                'file' => new UploadedFile($upsertRetainPath, 'upsert-retain.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk();

            $this->actingAs($user)->postJson('/cs-teams/upsert-team/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertOk();

            $reloadedA = CsRtOrderItem::findOrFail($origItemA->id);
            $this->assertSame(9, $reloadedA->quantity);
            $this->assertSame('Updated in place', $reloadedA->notes);
            // Unmentioned GADGET-B and CABLE-C retained.
            $this->assertCount(3, $order->fresh()->items()->get());
            $this->assertTrue(CsRtOrderItem::whereKey($origItemB->id)->exists());
        } finally {
            @unlink($upsertRetainPath);
        }

        // 3. Upsert + pruneMissing(true): updates WIDGET-A in place and deletes omitted items!
        CsRtOrdersTable::$pruneMissing = true;
        $upsertPrunePath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'status', 'notes'],
                ['ORD-UP1', 'paid', 'Upsert prune'],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Unit Price (cents)', 'Notes'],
                ['ORD-UP1', 'WIDGET-A', 12, 1300, 'Pruned rest'],
                ['ORD-UP1', 'CABLE-C', 2, 450, 'Kept C'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/cs-teams/upsert-team/orders/import/preview', [
                'file' => new UploadedFile($upsertPrunePath, 'upsert-prune.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk();

            $this->actingAs($user)->postJson('/cs-teams/upsert-team/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertOk();

            $finalItems = $order->fresh()->items()->orderBy('id')->get();
            $this->assertCount(2, $finalItems);
            $this->assertSame($origItemA->id, $finalItems[0]->id);
            $this->assertSame(12, $finalItems[0]->quantity);
            $this->assertFalse(CsRtOrderItem::whereKey($origItemB->id)->exists());
            $this->assertSame($skuC->id, $finalItems[1]->product_id);
        } finally {
            @unlink($upsertPrunePath);
        }
    }

    public function test_child_sheet_validation_atomic_rollback_and_sheet_qualified_error_csv(): void
    {
        $team = CsRtTeam::create(['name' => 'RollbackTeam', 'slug' => 'rollback-team']);
        CsRtProduct::create(['team_id' => $team->id, 'sku' => 'WIDGET-A', 'name' => 'Widget A']);

        Route::model('csTeam', CsRtTeam::class);
        Route::table('/cs-teams/{csTeam}/orders', CsRtOrdersTable::class)
            ->name('cs_teams.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        $badPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'status', 'notes'],
                ['ORD-BAD1', 'pending', 'Will roll back'],
                ['ORD-GOOD', 'paid', 'Valid order'],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Unit Price (cents)', 'Notes'],
                ['ORD-BAD1', 'WIDGET-A', -5, 1000, '=1+1'],
                ['ORD-GOOD', 'WIDGET-A', 2, 1000, 'Clean'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/cs-teams/rollback-team/orders/import/preview', [
                'file' => new UploadedFile($badPath, 'bad-child.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk();

            $preview->assertJsonPath('valid_rows', 1)
                ->assertJsonPath('invalid_rows', 1)
                ->assertJsonPath('errors.0.sheet', 'Rel_OrderItems')
                ->assertJsonPath('errors.0.row', 2)
                ->assertJsonPath('errors.0.field', 'quantity')
                ->assertJsonPath('detected_sheets.1.invalid_rows', 1)
                ->assertJsonPath('detected_sheets.1.valid_rows', 1);

            $errorUrl = (string) $preview->json('error_report_url');
            $this->assertNotSame('', $errorUrl);

            $errorCsvRes = $this->actingAs($user)->get($errorUrl)->assertOk();
            $errorCsv = ltrim($errorCsvRes->streamedContent(), "\xEF\xBB\xBF");
            $this->assertStringContainsString('_sheet,_row_number', $errorCsv);
            $this->assertStringContainsString('Rel_OrderItems,2,', $errorCsv);
            // Formula value echoed into error CSV is sanitized.
            $this->assertStringContainsString("'=1+1", $errorCsv);

            // Commit with skip_invalid_rows: false must return 422 and persist 0 orders/items!
            $this->actingAs($user)->postJson('/cs-teams/rollback-team/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertStatus(422)
                ->assertJsonValidationErrors(['sheets.Rel_OrderItems.2.quantity']);

            $this->assertSame(0, CsRtOrder::count());
            $this->assertSame(0, CsRtOrderItem::count());

            // Commit with skip_invalid_rows: true imports ORD-GOOD + its item cleanly, skipping ORD-BAD1 atomically!
            $this->actingAs($user)->postJson('/cs-teams/rollback-team/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => true,
            ])->assertOk()
                ->assertJsonPath('imported', 1)
                ->assertJsonPath('skipped', 1);

            $this->assertSame(['ORD-GOOD'], CsRtOrder::pluck('order_number')->all());
            $this->assertSame(1, CsRtOrderItem::count());
        } finally {
            @unlink($badPath);
        }
    }

    public function test_child_sheet_template_external_scoped_parent_from_values_and_csv_fallbacks(): void
    {
        $team = CsRtTeam::create(['name' => 'ExtraTeam', 'slug' => 'extra-team']);
        $skuA = CsRtProduct::create(['team_id' => $team->id, 'sku' => 'WIDGET-A', 'name' => 'Widget A']);
        $existingOrder = CsRtOrder::create(['team_id' => $team->id, 'order_number' => 'ORD-EXIST', 'status' => 'pending', 'notes' => 'Already in DB']);

        Route::model('csTeam', CsRtTeam::class);
        Route::table('/cs-teams/{csTeam}/orders', CsRtOrdersTable::class)
            ->name('cs_teams.orders')
            ->scopeBindings();

        $user = new GenericUser(['id' => 1]);

        // 1. XLSX import template emits Orders, Rel_OrderItems (with example row), Ref_Status, and Ref_ProductSku.
        $tplRes = $this->actingAs($user)
            ->get('/cs-teams/extra-team/orders/import/template?format=xlsx&layout=child_sheet')
            ->assertOk();

        $tplPath = $this->writeTempXlsx($tplRes->streamedContent());

        try {
            $sheets = $this->readAllSheets($tplPath);
            $this->assertArrayHasKey('Rel_OrderItems', $sheets);
            $this->assertArrayHasKey('Ref_ProductSku', $sheets);
            $this->assertSame(['order_number', 'status', 'notes'], $sheets['Orders'][0]);
            $this->assertSame(['Order Number', 'Product', 'Quantity', 'Unit Price (cents)', 'Notes'], $sheets['Rel_OrderItems'][0]);
            // Example row included on both sheets!
            $this->assertSame(['ORD-EX1', 'pending', 'Sample note'], $sheets['Orders'][1]);
            $this->assertSame(['ORD-EX1', 'WIDGET-A', '2', '1000', 'Example item'], $sheets['Rel_OrderItems'][1]);
        } finally {
            @unlink($tplPath);
        }

        // 2. workbook_or_scoped_db attaches Rel_OrderItems to existing ORD-EXIST absent from Sheet 1!
        CsRtOrdersTable::$allowExistingParents = true;
        CsRtOrdersTable::$syncMode = 'replace';
        $extPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'status', 'notes'],
            ],
            'Rel_OrderItems' => [
                ['Order Number', 'Product', 'Quantity', 'Unit Price (cents)', 'Notes'],
                ['ORD-EXIST', 'WIDGET-A', 7, 900, 'Attached to existing parent'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/cs-teams/extra-team/orders/import/preview', [
                'file' => new UploadedFile($extPath, 'ext-parent.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk()->assertJsonPath('invalid_rows', 0);

            $this->actingAs($user)->postJson('/cs-teams/extra-team/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertOk();

            $attached = $existingOrder->fresh()->items()->get();
            $this->assertCount(1, $attached);
            $this->assertSame($skuA->id, $attached[0]->product_id);
            $this->assertSame(7, $attached[0]->quantity);
        } finally {
            @unlink($extPath);
        }

        // 3. CSV fallback headers & reject mode.
        CsRtOrdersTable::$csvFallback = 'delimited';
        $csvRes = $this->actingAs($user)->postJson('/cs-teams/extra-team/orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
        ])->assertOk();
        $this->assertSame('delimited', $csvRes->headers->get('X-Tabula-Export-Fallback'));

        CsRtOrdersTable::$csvFallback = 'reject';
        $this->actingAs($user)->postJson('/cs-teams/extra-team/orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['format']);

        // 4. Shorthand XlsxChildSheet::fromValues() round-trip on BelongsToMany tags!
        $tagPhp = CsRtTag::create(['team_id' => $team->id, 'slug' => 'php', 'name' => 'PHP']);
        $tagVue = CsRtTag::create(['team_id' => $team->id, 'slug' => 'vue', 'name' => 'Vue']);

        Route::table('/cs-val-teams/{csTeam}/orders', CsRtFromValuesTable::class)
            ->name('cs_val_teams.orders')
            ->scopeBindings();

        $valPath = $this->writeWorkbookSheets([
            'Orders' => [
                ['order_number', 'status', 'tags'],
                ['ORD-EXIST', 'pending', ''],
            ],
            'Rel_Tags' => [
                ['Order Number', 'Tag'],
                ['ORD-EXIST', 'php'],
                ['ORD-EXIST', 'vue'],
            ],
        ]);

        try {
            $preview = $this->actingAs($user)->post('/cs-val-teams/extra-team/orders/import/preview', [
                'file' => new UploadedFile($valPath, 'from-values.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            ])->assertOk()->assertJsonPath('valid_rows', 1)->assertJsonPath('invalid_rows', 0);

            $this->actingAs($user)->postJson('/cs-val-teams/extra-team/orders/import', [
                'import_token' => $preview->json('import_token'),
                'mapping' => $preview->json('detected_mapping'),
                'skip_invalid_rows' => false,
            ])->assertOk();

            $this->assertSame(
                [$tagPhp->id, $tagVue->id],
                $existingOrder->fresh()->tags()->orderBy('slug')->pluck('cs_rt_tags.id')->all(),
            );
        } finally {
            @unlink($valPath);
        }
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('cs_rt_order_tag');
        Schema::dropIfExists('cs_rt_tags');
        Schema::dropIfExists('cs_rt_order_items');
        Schema::dropIfExists('cs_rt_orders');
        Schema::dropIfExists('cs_rt_products');
        Schema::dropIfExists('cs_rt_teams');

        Schema::create('cs_rt_teams', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('cs_rt_products', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('cs_rt_teams')->cascadeOnDelete();
            $table->string('sku');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('cs_rt_orders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('cs_rt_teams')->cascadeOnDelete();
            $table->string('order_number');
            $table->string('status')->default('pending');
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('cs_rt_order_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('cs_rt_teams')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('cs_rt_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('cs_rt_products')->cascadeOnDelete();
            $table->integer('quantity')->default(1);
            $table->integer('unit_price_cents')->default(0);
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('cs_rt_tags', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained('cs_rt_teams')->cascadeOnDelete();
            $table->string('slug');
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('cs_rt_order_tag', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('cs_rt_orders')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('cs_rt_tags')->cascadeOnDelete();
        });
    }

    private function writeTempXlsx(string $bytes): string
    {
        $base = tempnam(sys_get_temp_dir(), 'cs_xlsx_');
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
        $base = tempnam(sys_get_temp_dir(), 'cs_edit_');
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

    private function createXPath(string $xml): DOMXPath
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml);
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        return $xpath;
    }

    /**
     * @return list<string>
     */
    private function extractWorkbookSheetNames(string $workbookXml): array
    {
        $xpath = $this->createXPath($workbookXml);
        $names = [];

        foreach ($xpath->query('//s:sheets/s:sheet') as $node) {
            $name = $node->attributes?->getNamedItem('name')?->nodeValue;

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }
}

final class CsRtTeam extends Model
{
    protected $table = 'cs_rt_teams';

    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}

final class CsRtProduct extends Model
{
    protected $table = 'cs_rt_products';

    protected $guarded = [];
}

final class CsRtTag extends Model
{
    protected $table = 'cs_rt_tags';

    protected $guarded = [];
}

final class CsRtOrder extends Model
{
    protected $table = 'cs_rt_orders';

    protected $guarded = [];

    public function items(): HasMany
    {
        return $this->hasMany(CsRtOrderItem::class, 'order_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(CsRtTag::class, 'cs_rt_order_tag', 'order_id', 'tag_id');
    }
}

final class CsRtOrderItem extends Model
{
    protected $table = 'cs_rt_order_items';

    protected $guarded = [];

    public function order(): BelongsTo
    {
        return $this->belongsTo(CsRtOrder::class, 'order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CsRtProduct::class, 'product_id');
    }
}

final class CsRtOrdersTable extends AbstractTable
{
    public static string $syncMode = 'replace';

    /** @var list<string> */
    public static array $upsertBy = ['product_sku'];

    public static bool $pruneMissing = true;

    public static bool $allowExistingParents = false;

    public static string $csvFallback = 'delimited';

    public function name(): string
    {
        return 'orders';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('csTeam');

        return CsRtOrder::query()
            ->when($team instanceof CsRtTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order Number'),
            TextColumn::make('status', 'Status')
                ->component(SelectCell::make()->options(['pending' => 'Pending', 'paid' => 'Paid'])),
            TextColumn::make('notes', 'Notes'),
        ];
    }

    public function export(): ?ExportConfig
    {
        $team = $this->context()->route('csTeam');
        $teamId = $team instanceof CsRtTeam ? $team->id : 0;

        return ExportConfig::make()
            ->formats(['xlsx', 'csv'])
            ->multiSelectMode(XlsxMultiSelectMode::ChildSheet)
            ->allowMultiSelectModeSelection([XlsxMultiSelectMode::Delimited, XlsxMultiSelectMode::ChildSheet])
            ->freezeHeaderRow()
            ->autoFilter()
            ->csvChildSheetFallback(self::$csvFallback)
            ->childSheet($this->buildChildSheet($teamId));
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('csTeam');
        $teamId = $team instanceof CsRtTeam ? $team->id : 0;

        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->parentKey('order_number')
            ->upsertBy('order_number')
            ->fillScope(['team_id' => $teamId])
            ->multiSelectMode(XlsxMultiSelectMode::ChildSheet)
            ->columns([
                ImportColumn::make('order_number')->required()->example('ORD-EX1'),
                ImportColumn::make('status')->default('pending')->example('pending'),
                ImportColumn::make('notes')->example('Sample note'),
            ])
            ->childSheet($this->buildChildSheet($teamId));
    }

    private function buildChildSheet(int $teamId): XlsxChildSheet
    {
        $sheet = XlsxChildSheet::make('items', 'items', 'Rel_OrderItems')
            ->label('Order Line Items')
            ->parentKey('order_number', 'Order Number')
            ->parentLinkMode(self::$allowExistingParents ? 'workbook_or_scoped_db' : 'workbook')
            ->syncMode(self::$syncMode)
            ->upsertBy(self::$upsertBy)
            ->pruneMissing(self::$pruneMissing)
            ->exportQuery(static fn (Builder $q) => $q->orderBy('id'))
            ->columns([
                XlsxChildColumn::make('product_sku', 'Product')
                    ->required()
                    ->example('WIDGET-A')
                    ->belongsTo(
                        CsRtProduct::class,
                        'sku',
                        'product_id',
                        scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                    ),
                XlsxChildColumn::make('quantity', 'Quantity')
                    ->required()
                    ->rules(['integer', 'min:1'])
                    ->example(2),
                XlsxChildColumn::make('unit_price_cents', 'Unit Price (cents)')
                    ->required()
                    ->rules(['integer', 'min:0'])
                    ->example(1000),
                XlsxChildColumn::make('notes', 'Notes')
                    ->nullable()
                    ->example('Example item'),
            ]);

        return $sheet;
    }
}

final class CsRtFromValuesTable extends AbstractTable
{
    public function name(): string
    {
        return 'orders';
    }

    public function query(): Builder
    {
        $team = $this->context()->route('csTeam');

        return CsRtOrder::query()
            ->when($team instanceof CsRtTeam, static fn (Builder $q) => $q->where('team_id', $team->id));
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            TextColumn::make('status'),
        ];
    }

    public function import(): ?ImportConfig
    {
        $team = $this->context()->route('csTeam');
        $teamId = $team instanceof CsRtTeam ? $team->id : 0;

        return ImportConfig::make()
            ->formats(['xlsx'])
            ->parentKey('order_number')
            ->upsertBy('order_number')
            ->fillScope(['team_id' => $teamId])
            ->multiSelectMode(XlsxMultiSelectMode::ChildSheet)
            ->columns([
                ImportColumn::make('order_number')->required(),
                ImportColumn::make('status')->default('pending'),
                ImportColumn::make('tags')->belongsToMany(
                    'tags',
                    CsRtTag::class,
                    'slug',
                    scope: static fn (Builder $q) => $q->where('team_id', $teamId),
                ),
            ])
            ->childSheet(XlsxChildSheet::fromValues('tags', 'tags', 'tag', 'Rel_Tags'));
    }
}
