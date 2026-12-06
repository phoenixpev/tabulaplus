<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature;

use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use Generator;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Reader\XLSX\Options as ReaderOptions;
use OpenSpout\Reader\XLSX\Reader;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Enums\ExecutionMode;
use Tabula\Exports\Drivers\OpenSpoutXlsxDriver;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Exports\XlsxDropdownInjector;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Imports\ImportColumn;
use Tabula\Imports\ImportConfig;
use Tabula\TableConfig;
use Tabula\Tests\TestCase;
use ZipArchive;

final class TableExportsRelationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set('tabula.routing.export_throttle', null);
        $this->createRelationalSchema();
    }

    protected function tearDown(): void
    {
        ExpRelOrdersExportTable::$executionMode = ExecutionMode::Sync;
        ExpRelOrdersClosureGuardTable::$lookupExecuted = false;
        Model::preventLazyLoading(false);
        Relation::morphMap([], merge: false);

        parent::tearDown();
    }

    public function test_wildcard_extraction_eager_load_preservation_and_normalization_rules(): void
    {
        // 1. extractWildcardEagerLoad() rules
        $this->assertNull(ExportValueExtractor::extractWildcardEagerLoad('customer.name'));
        $this->assertNull(ExportValueExtractor::extractWildcardEagerLoad('plain_column'));
        $this->assertNull(ExportValueExtractor::extractWildcardEagerLoad('.*'));
        $this->assertSame('items', ExportValueExtractor::extractWildcardEagerLoad('items.*.sku'));
        $this->assertSame('items', ExportValueExtractor::extractWildcardEagerLoad('items.*'));
        $this->assertSame('items.product', ExportValueExtractor::extractWildcardEagerLoad('items.*.product.name'));
        $this->assertSame('items.tags', ExportValueExtractor::extractWildcardEagerLoad('items.*.tags.*.name'));
        $this->assertSame('posts', ExportValueExtractor::extractWildcardEagerLoad('posts.*.title'));
        $this->assertSame('tags', ExportValueExtractor::extractWildcardEagerLoad('tags.*.pivot.role'));
        $this->assertSame('items.tags', ExportValueExtractor::extractWildcardEagerLoad('items.*.tags.*.pivot.assigned_by'));

        // 2. Column::getEagerLoads() avoids duplicates and skips non-wildcard dot-relations & jsonPath
        $explicitAndWildcard = TextColumn::make('items.*.sku')->with('items:id,order_id,sku');
        $this->assertSame(['items:id,order_id,sku'], $explicitAndWildcard->getEagerLoads());

        $wildcardOnly = TextColumn::make('items.*.product.name');
        $this->assertSame(['items.product'], $wildcardOnly->getEagerLoads());

        $dotOnly = TextColumn::make('customer.name');
        $this->assertSame([], $dotOnly->getEagerLoads());

        $jsonPathCol = TextColumn::make('meta_items')->jsonPath('payload->tier');
        $this->assertSame([], $jsonPathCol->getEagerLoads());

        // 3. applyColumnEagerLoads preserves pre-existing constrained loads, ignores JSON wildcard arrays, and checks getRelationEagerLoads
        $customRelComponent = new class extends CellComponent
        {
            public function component(): string
            {
                return 'app:rel-cell';
            }

            /**
             * @return list<string>
             */
            public function getRelationEagerLoads(Column $column): array
            {
                return ['invoice'];
            }
        };

        $query = ExpRelOrder::query()->with(['items:id,order_id,sku']);
        ExportValueExtractor::applyColumnEagerLoads($query, [
            TextColumn::make('items.*.product.name'),
            TextColumn::make('payload.*.code'),
            Column::make('inv')->component($customRelComponent),
        ], autoLoadDotRelations: true);

        $eagerLoads = $query->getEagerLoads();
        $this->assertArrayHasKey('items', $eagerLoads);
        $this->assertArrayHasKey('items.product', $eagerLoads);
        $this->assertArrayHasKey('invoice', $eagerLoads);
        $this->assertArrayNotHasKey('payload', $eagerLoads);

        // Verify constrained select on 'items' was NOT overwritten by addNestedWiths('items.product')
        $country = ExpRelCountry::create(['name' => 'Canada', 'code' => 'CA']);
        $customer = ExpRelCustomer::create(['country_id' => $country->id, 'name' => 'Alice', 'email' => 'a@test.local']);
        $product = ExpRelProduct::create(['name' => 'Widget', 'sku' => 'WDG-1']);
        $order = ExpRelOrder::create([
            'customer_id' => $customer->id,
            'order_number' => 'ORD-CONSTRAINED',
            'status' => 'pending',
            'tier' => 'gold',
        ]);
        ExpRelOrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'sku' => 'SKU-KEEP', 'qty' => 3]);

        $loadedOrder = $query->findOrFail($order->id);
        $firstItem = $loadedOrder->items->first();
        $this->assertNotNull($firstItem);
        $this->assertSame('SKU-KEEP', $firstItem->sku);
        $this->assertNull($firstItem->getAttribute('qty'));

        // 4. ExportValueExtractor::normalize() exhaustive matrix
        $this->assertNull(ExportValueExtractor::normalize(null));
        $this->assertSame(0, ExportValueExtractor::normalize(0));
        $this->assertSame('0', ExportValueExtractor::normalize('0'));
        $this->assertFalse(ExportValueExtractor::normalize(false));
        $this->assertSame('gold', ExportValueExtractor::normalize(ExpRelTierEnum::Gold));
        $this->assertSame('Standard', ExportValueExtractor::normalize(ExpRelUnitEnum::Standard));

        $dt = new DateTimeImmutable('2026-05-01T12:30:00+00:00');
        $this->assertSame($dt->format(DATE_ATOM), ExportValueExtractor::normalize($dt));

        // Traversable converted BEFORE __toString() (no Collection JSON leak!)
        $collection = new EloquentCollection([
            new ExpRelTag(['name' => 'Alpha']),
            new ExpRelTag(['name' => 'Beta']),
        ]);
        $this->assertSame('Alpha, Beta', ExportValueExtractor::normalize($collection));

        $generator = (static function (): Generator {
            yield 'First';
            yield null;
            yield '';
            yield '0';
            yield 0;
            yield false;
            yield true;
        })();
        $this->assertSame('First | 0 | 0 | false | true', ExportValueExtractor::normalize($generator, ' | '));

        // Model normalized BEFORE __toString() (name ?? title ?? label ?? key)
        $namedModel = new ExpRelCountry(['name' => 'France', 'code' => 'FR']);
        $this->assertSame('France', ExportValueExtractor::normalize($namedModel));

        $keyOnlyModel = new class extends Model
        {
            protected $table = 'rel_countries';

            protected $guarded = [];

            public function __toString(): string
            {
                return '{"leaked_column":"secret"}';
            }
        };
        $keyOnlyModel->setRawAttributes(['id' => 77, 'secret' => 'do-not-leak'], true);
        $this->assertSame('77', ExportValueExtractor::normalize($keyOnlyModel));

        // TagListCell list plucking, nested lists, empty lists, associative maps
        $this->assertSame('VIP, Urgent', ExportValueExtractor::normalize([
            ['value' => '1', 'label' => 'VIP', 'tone' => 'green'],
            ['value' => '2', 'label' => 'Urgent', 'tone' => 'red'],
        ]));
        $this->assertSame('A, B, C', ExportValueExtractor::normalize([['A', null, ''], ['B', 'C'], []]));
        $this->assertSame('', ExportValueExtractor::normalize([]));
        $this->assertSame('{"k":"v"}', ExportValueExtractor::normalize(['k' => 'v']));

        // MaskedTextCell zero-leak guard runs BEFORE exportFormat()
        $req = Request::create('/');
        $maskedCol = Column::make('order_number')
            ->component(MaskedTextCell::make())
            ->exportFormat(static fn (mixed $v): string => 'LEAK:'.$v);
        $this->assertStringNotContainsString('ORD-CONSTRAINED', (string) $maskedCol->formatForExport($loadedOrder, $req));
        $this->assertStringContainsString('••••', (string) $maskedCol->formatForExport($loadedOrder, $req));

        // TextCell with DateTimeInterface normalizes to ATOM rather than json_encode
        $dateRow = (object) ['created_at' => $dt];
        $textDateCol = TextColumn::make('created_at');
        $this->assertSame($dt->format(DATE_ATOM), $textDateCol->formatForExport($dateRow, $req));
    }

    public function test_all_eleven_eloquent_relationship_types_export_cleanly_with_zero_n_plus_one(): void
    {
        Model::preventLazyLoading(true);

        [$firstIds] = $this->seedRichRelationalDataset(2);

        Route::table('/rel-orders', ExpRelOrdersExportTable::class)->name('rel.orders');
        Route::table('/rel-comments', ExpRelCommentsMorphToTable::class)->name('rel.comments');
        Route::table('/rel-morph-tags', ExpRelMorphTagsExportTable::class)->name('rel.morph_tags');

        $orderColumns = [
            'order_number',
            'customer_name',
            'customer_country',
            'invoice_num',
            'item_skus',
            'item_products',
            'tags_list',
            'tag_names',
            'tag_roles',
            'nested_item_tags',
            'shipment_code',
            'deployments',
            'image_url',
            'comment_bodies',
            'morph_tag_names',
            'morph_tag_weights',
        ];

        // 1. Count queries for 2 rows (CSV filtered sync)
        DB::flushQueryLog();
        DB::enableQueryLog();

        $csvRes2 = $this->postJson('/rel-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => $orderColumns,
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();

        $queriesFor2 = count(DB::getQueryLog());
        $csv2 = $csvRes2->streamedContent();
        DB::disableQueryLog();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv2);
        $this->assertStringContainsString("'=cmd|calc", $csv2);
        $this->assertStringContainsString('Widget | Gadget', $csv2);
        $this->assertStringContainsString('Canada', $csv2);
        $this->assertStringContainsString('INV-1', $csv2);
        $this->assertStringContainsString('TRK-1', $csv2);
        $this->assertStringContainsString('v1.0, v1.1', $csv2);
        $this->assertStringContainsString('https://cdn.example.test/1.png', $csv2);
        $this->assertStringContainsString('primary, secondary', $csv2);
        $this->assertStringContainsString('Priority, Express', $csv2);
        $this->assertStringContainsString('hot, fragile', $csv2);
        $this->assertStringContainsString('90, 50', $csv2);
        // Zero Collection/Model JSON leaks anywhere in CSV
        $this->assertStringNotContainsString('[{"id":', $csv2);
        $this->assertStringNotContainsString('"pivot":', $csv2);

        // 2. Seed 8 more rows (total 10 rows) and verify IDENTICAL query count (zero N+1!)
        $this->seedRichRelationalDataset(8, startOffset: 3);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $csvRes10 = $this->postJson('/rel-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => $orderColumns,
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();

        $queriesFor10 = count(DB::getQueryLog());
        $csv10 = $csvRes10->streamedContent();
        DB::disableQueryLog();

        $this->assertSame($queriesFor2, $queriesFor10, 'Query count must stay constant as exported rows grow from 2 to 10.');
        $this->assertStringContainsString('ORD-10', $csv10);

        // 3. Selected scope export (only selected key)
        Model::preventLazyLoading(false);
        $listRes = $this->getJson('/rel-orders')->assertOk();
        Model::preventLazyLoading(true);
        $rowKey = (string) $listRes->json('data.0._key');

        $selectedCsv = $this->postJson('/rel-orders/export', [
            'format' => 'csv',
            'scope' => 'selected',
            'columns' => ['order_number', 'customer_name', 'item_skus', 'tag_roles'],
            'keys' => [$rowKey],
            'excluded_keys' => [],
            'expected_count' => 1,
            'query' => [],
        ])->assertOk()->streamedContent();

        $this->assertStringContainsString('ORD-1', $selectedCsv);
        $this->assertStringContainsString('primary, secondary', $selectedCsv);
        $this->assertStringNotContainsString('ORD-2', $selectedCsv);

        // 4. MorphTo with ->withMorph() and zero N+1 across 2 vs 10 comments
        DB::flushQueryLog();
        DB::enableQueryLog();

        $commentCsv = $this->postJson('/rel-comments/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['body', 'target_order', 'target_customer'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $commentQueries11 = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertStringContainsString("'+bad-formula", $commentCsv);
        $this->assertStringContainsString('ORD-1', $commentCsv);
        $this->assertStringContainsString('Alice 1', $commentCsv);

        // Add 5 more comments and assert query count stays strictly constant (zero N+1 on MorphTo + morphWith!)
        $extraOrder = ExpRelOrder::query()->firstOrFail();
        for ($c = 0; $c < 5; $c++) {
            ExpRelComment::create([
                'commentable_type' => ExpRelOrder::class,
                'commentable_id' => $extraOrder->id,
                'body' => 'Extra '.$c,
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->postJson('/rel-comments/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['body', 'target_order', 'target_customer'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $commentQueries16 = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($commentQueries11, $commentQueries16, 'MorphTo with withMorph() must keep constant query count.');

        // 5. MorphedByMany export
        $morphTagCsv = $this->postJson('/rel-morph-tags/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['name', 'linked_orders'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $this->assertStringContainsString('hot', $morphTagCsv);
        $this->assertStringContainsString('ORD-1', $morphTagCsv);

        // 6. Queued GenerateTableExportJob (both selected and filtered)
        $actor = new GenericUser(['id' => 1]);
        ExpRelOrdersExportTable::$executionMode = ExecutionMode::Queued;

        try {
            $queuedInit = $this->actingAs($actor)->postJson('/rel-orders/export', [
                'format' => 'xlsx',
                'scope' => 'selected',
                'columns' => ['order_number', 'team_id', 'status', 'item_skus', 'tag_names'],
                'keys' => [$rowKey],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(202);

            $statusRes = $this->actingAs($actor)->getJson((string) $queuedInit->json('status_url'))->assertOk();
            $statusRes->assertJsonPath('status', 'completed')->assertJsonPath('processed_rows', 1);

            $xlsxDownload = $this->actingAs($actor)->get((string) $statusRes->json('download_url'))->assertOk();
            $xlsxBinary = $xlsxDownload->streamedContent();
            $this->assertNotEmpty($xlsxBinary);

            $tempQueuedPath = tempnam(sys_get_temp_dir(), 'tabula_q_xlsx_').'.xlsx';
            file_put_contents($tempQueuedPath, $xlsxBinary);

            try {
                $sheetNames = $this->readXlsxSheetNames($tempQueuedPath);
                $this->assertSame(['Exp Rel Orders Export', 'Ref_Teams', 'Ref_Status'], $sheetNames);
            } finally {
                @unlink($tempQueuedPath);
            }

            // Also test queued filtered scope across all 10 rows
            $queuedFiltered = $this->actingAs($actor)->postJson('/rel-orders/export', [
                'format' => 'xlsx',
                'scope' => 'filtered',
                'columns' => ['order_number', 'customer_name', 'item_skus', 'tag_roles', 'deployments'],
                'keys' => [],
                'excluded_keys' => [],
                'query' => [],
            ])->assertStatus(202);

            $filteredStatus = $this->actingAs($actor)->getJson((string) $queuedFiltered->json('status_url'))->assertOk();
            $filteredStatus->assertJsonPath('status', 'completed')->assertJsonPath('processed_rows', 10);

            $filteredDownload = $this->actingAs($actor)->get((string) $filteredStatus->json('download_url'))->assertOk();
            $tempFilteredPath = tempnam(sys_get_temp_dir(), 'tabula_qf_xlsx_').'.xlsx';
            file_put_contents($tempFilteredPath, $filteredDownload->streamedContent());

            try {
                $reader = new Reader;
                $reader->open($tempFilteredPath);
                $firstSheetRows = [];

                try {
                    foreach ($reader->getSheetIterator() as $sheet) {
                        foreach ($sheet->getRowIterator() as $row) {
                            $firstSheetRows[] = $row->toArray();
                        }
                        break;
                    }
                } finally {
                    $reader->close();
                }

                $this->assertCount(11, $firstSheetRows);
                $this->assertSame('ORD-1', $firstSheetRows[1][0]);
                $this->assertSame('Alice 1', $firstSheetRows[1][1]);
                $this->assertSame('primary, secondary', $firstSheetRows[1][3]);
                $this->assertSame('v1.0, v1.1', $firstSheetRows[1][4]);
            } finally {
                @unlink($tempFilteredPath);
            }
        } finally {
            ExpRelOrdersExportTable::$executionMode = ExecutionMode::Sync;
        }
    }

    public function test_csv_export_does_not_execute_xlsx_lookup_from_query_closures(): void
    {
        $this->seedRichRelationalDataset(1);
        Route::table('/rel-orders-closure-guard', ExpRelOrdersClosureGuardTable::class)->name('rel.closure_guard');

        ExpRelOrdersClosureGuardTable::$lookupExecuted = false;

        $this->postJson('/rel-orders-closure-guard/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'team_id'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $this->assertFalse(ExpRelOrdersClosureGuardTable::$lookupExecuted);

        $this->postJson('/rel-orders-closure-guard/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'team_id'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $this->assertTrue(ExpRelOrdersClosureGuardTable::$lookupExecuted);
    }

    public function test_multisheet_xlsx_export_has_minimal_lookup_sheets_and_valid_ooxml_dropdowns(): void
    {
        $this->seedRichRelationalDataset(5);
        Route::table('/rel-xlsx-orders', ExpRelOrdersXlsxDropdownTable::class)->name('rel.xlsx_orders');

        $response = $this->postJson('/rel-xlsx-orders/export', [
            'format' => 'xlsx',
            'scope' => 'filtered',
            'columns' => ['order_number', 'team_id', 'tag_names', 'status', 'tier'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk();

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $response->headers->get('Content-Type'),
        );

        $tempPath = tempnam(sys_get_temp_dir(), 'tabula_rel_xlsx_').'.xlsx';
        file_put_contents($tempPath, $response->streamedContent());

        try {
            $reader = new Reader(new ReaderOptions(SHOULD_PRESERVE_EMPTY_ROWS: true));
            $reader->open($tempPath);

            $sheetsData = [];

            try {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $rows = [];

                    foreach ($sheet->getRowIterator() as $rowIndex => $row) {
                        $rows[$rowIndex] = $row->toArray();
                    }

                    $sheetsData[$sheet->getName()] = $rows;
                }
            } finally {
                $reader->close();
            }

            $sheetNames = array_keys($sheetsData);
            $this->assertSame([
                'Exp Rel Orders Xlsx Dropdown',
                "Ref_Team's Roster",
                'Ref_Tags',
                'Ref_Status',
                'Ref_Tier',
            ], $sheetNames);

            // Primary sheet includes metadata header (rows 1..4 + blank row 5), header at row 6, 5 data rows (7..11)
            $primaryRows = $sheetsData['Exp Rel Orders Xlsx Dropdown'];
            $this->assertSame(['Order #', 'Team', 'Tags', 'Status', 'Tier'], $primaryRows[6]);
            $this->assertSame('ORD-1', $primaryRows[7][0]);

            // Lookup sheets remain strictly 1-2 minimal columns and formula-sanitized
            $this->assertSame(['Value', 'Label'], $sheetsData["Ref_Team's Roster"][1]);
            $this->assertSame(["'=EvilTeam", 'Team Alpha'], [
                $sheetsData["Ref_Team's Roster"][2][0],
                $sheetsData["Ref_Team's Roster"][2][1],
            ]);
            $this->assertCount(2, $sheetsData["Ref_Team's Roster"][1]);

            $this->assertSame(['Value'], $sheetsData['Ref_Tags'][1]);
            $this->assertCount(1, $sheetsData['Ref_Tags'][1]);

            // Inspect OOXML xl/worksheets/sheet1.xml directly
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tempPath) === true);
            $sheet1Xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            $this->assertIsString($sheet1Xml);
            $this->assertStringNotContainsString('showDropDown="1"', $sheet1Xml);

            $dom = new DOMDocument;
            $this->assertTrue($dom->loadXML($sheet1Xml));

            $xpath = new DOMXPath($dom);
            $xpath->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

            $dvContainer = $xpath->query('/x:worksheet/x:dataValidations')->item(0);
            $this->assertNotNull($dvContainer);
            $this->assertSame('4', $dvContainer->attributes?->getNamedItem('count')?->nodeValue);

            // Verify valid OOXML element ordering: sheetData precedes dataValidations, which precedes pageMargins/legacyDrawing
            $childNames = [];

            foreach ($dom->documentElement->childNodes as $child) {
                if ($child instanceof \DOMElement) {
                    $childNames[] = $child->localName;
                }
            }

            $sheetDataPos = array_search('sheetData', $childNames, true);
            $dvPos = array_search('dataValidations', $childNames, true);
            $legacyPos = array_search('legacyDrawing', $childNames, true);
            $this->assertNotFalse($sheetDataPos);
            $this->assertNotFalse($dvPos);
            $this->assertLessThan($dvPos, $sheetDataPos);

            if ($legacyPos !== false) {
                $this->assertLessThan($legacyPos, $dvPos);
            }

            $validations = $xpath->query('/x:worksheet/x:dataValidations/x:dataValidation');
            $this->assertSame(4, $validations->length);

            // Col B (index 1): single-value strict stop dropdown with escaped single quote and expanded row range (maxValidationRows = 3, dataRows = 5 -> 7..11)
            $teamDv = $validations->item(0);
            $this->assertSame('list', $teamDv->attributes?->getNamedItem('type')?->nodeValue);
            $this->assertSame('stop', $teamDv->attributes?->getNamedItem('errorStyle')?->nodeValue);
            $this->assertSame('B7:B11', $teamDv->attributes?->getNamedItem('sqref')?->nodeValue);
            $this->assertSame("'Ref_Team''s Roster'!\$A\$2:\$A\$3", $xpath->query('x:formula1', $teamDv)->item(0)?->nodeValue);

            // Col C (index 2): multi-value non-blocking information dropdown with prompt
            $tagsDv = $validations->item(1);
            $this->assertSame('information', $tagsDv->attributes?->getNamedItem('errorStyle')?->nodeValue);
            $this->assertSame('Select or list values', $tagsDv->attributes?->getNamedItem('promptTitle')?->nodeValue);
            $this->assertSame('Choose from Ref sheet or enter comma-separated values', $tagsDv->attributes?->getNamedItem('prompt')?->nodeValue);
            $this->assertSame('C7:C1006', $tagsDv->attributes?->getNamedItem('sqref')?->nodeValue);
            $this->assertSame("'Ref_Tags'!\$A\$2:\$A\$3", $xpath->query('x:formula1', $tagsDv)->item(0)?->nodeValue);

            // Col D & E: auto-generated SelectCell and EnumCell lookups
            $statusDv = $validations->item(2);
            $this->assertSame('stop', $statusDv->attributes?->getNamedItem('errorStyle')?->nodeValue);
            $this->assertSame("'Ref_Status'!\$A\$2:\$A\$3", $xpath->query('x:formula1', $statusDv)->item(0)?->nodeValue);

            $tierDv = $validations->item(3);
            $this->assertSame("'Ref_Tier'!\$A\$2:\$A\$3", $xpath->query('x:formula1', $tierDv)->item(0)?->nodeValue);
        } finally {
            @unlink($tempPath);
        }
    }

    public function test_xlsx_lookup_sheet_sanitization_deduplication_and_column_letter_helpers(): void
    {
        $this->assertSame('A', XlsxDropdownInjector::columnLetter(0));
        $this->assertSame('Z', XlsxDropdownInjector::columnLetter(25));
        $this->assertSame('AA', XlsxDropdownInjector::columnLetter(26));
        $this->assertSame('AZ', XlsxDropdownInjector::columnLetter(51));
        $this->assertSame('BA', XlsxDropdownInjector::columnLetter(52));

        $sanitized = XlsxLookupSheet::sanitizeSheetName('[Invalid]:*?/\History_Extremely_Long_Name_Here');
        $this->assertLessThanOrEqual(31, mb_strlen($sanitized, 'UTF-8'));
        $this->assertStringStartsWith('Ref_', $sanitized);
        $this->assertDoesNotMatchRegularExpression('/[\[\]:*?\/\\\\]/', $sanitized);

        $historySanitized = XlsxLookupSheet::sanitizeSheetName('History');
        $this->assertSame('Ref_History', $historySanitized);

        $longSheet1 = XlsxLookupSheet::make('col_a', 'Ref_VeryLongReferenceLookupName12345', ['One']);
        $longSheet2 = XlsxLookupSheet::make('col_b', 'Ref_VeryLongReferenceLookupName12345', ['Two']);

        $resolved = XlsxLookupSheet::resolveForColumns(
            columns: [],
            explicitSheets: [$longSheet1, $longSheet2],
            request: Request::create('/'),
        );

        $this->assertCount(2, $resolved);
        $this->assertNotSame($resolved[0]->sheetName, $resolved[1]->sheetName);
        $this->assertLessThanOrEqual(31, mb_strlen($resolved[0]->sheetName, 'UTF-8'));
        $this->assertLessThanOrEqual(31, mb_strlen($resolved[1]->sheetName, 'UTF-8'));
        $this->assertStringEndsWith('_2', $resolved[1]->sheetName);

        // fromQuery selects only 1-2 columns and respects limit
        ExpRelTeam::create(['name' => 'Gamma']);
        ExpRelTeam::create(['name' => 'Delta']);
        ExpRelTeam::create(['name' => 'Epsilon']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $fromQuerySheet = XlsxLookupSheet::fromQuery(
            columnKey: 'team_id',
            sheetName: 'Teams',
            query: ExpRelTeam::query()->orderBy('id'),
            valueColumn: 'id',
            labelColumn: 'name',
            limit: 2,
        );
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('"id", "name"', $queries[0]['query']);
        $this->assertStringNotContainsString('*', $queries[0]['query']);
        $this->assertSame(['Value', 'Label'], $fromQuerySheet->headers);
        $this->assertCount(2, $fromQuerySheet->rows);

        // includeRelationLookups(false) disables auto-generated SelectCell/EnumCell sheets
        $exportCfg = ExportConfig::make()->includeRelationLookups(false);
        $importCfg = ImportConfig::make()->includeRelationLookups(false);
        $this->assertFalse($exportCfg->shouldIncludeRelationLookups());
        $this->assertFalse($importCfg->shouldIncludeRelationLookups());

        $disabledAuto = XlsxLookupSheet::resolveForColumns(
            columns: [EnumColumn::make('tier')->enum(ExpRelTierEnum::class)],
            explicitSheets: [],
            request: Request::create('/'),
            includeAutoLookups: $exportCfg->shouldIncludeRelationLookups(),
        );
        $this->assertSame([], $disabledAuto);
    }

    public function test_page_scope_export_and_table_listing_wildcard_with_morph_under_strict_lazy_loading(): void
    {
        Model::preventLazyLoading(true);

        $this->seedRichRelationalDataset(3);
        Route::table('/rel-listing-wildcard', ExpRelListingWildcardOrdersTable::class)->name('rel.listing_wildcard');

        // Normal GET listing loads wildcard items.*.sku and withMorph without lazy loading!
        $this->getJson('/rel-listing-wildcard')
            ->assertOk()
            ->assertJsonPath('data.0.cells.order_number', 'ORD-1');

        // Page scope CSV export respects page/per_page and zero N+1
        $pageCsv = $this->postJson('/rel-listing-wildcard/export', [
            'format' => 'csv',
            'scope' => 'page',
            'columns' => ['order_number', 'item_skus', 'customer_name'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => ['page' => 2, 'per_page' => 1],
        ])->assertOk()->streamedContent();

        $this->assertStringContainsString('ORD-2', $pageCsv);
        $this->assertStringContainsString('Alice 2', $pageCsv);
        $this->assertStringNotContainsString('ORD-1', $pageCsv);
        $this->assertStringNotContainsString('ORD-3', $pageCsv);
    }

    public function test_null_relations_empty_collections_and_empty_lookup_sheets(): void
    {
        Model::preventLazyLoading(true);

        ExpRelOrder::create([
            'order_number' => 'ORD-EMPTY',
            'status' => 'pending',
            'tier' => 'gold',
        ]);

        Route::table('/rel-empty-orders', ExpRelOrdersExportTable::class)->name('rel.empty_orders');

        $csv = $this->postJson('/rel-empty-orders/export', [
            'format' => 'csv',
            'scope' => 'filtered',
            'columns' => ['order_number', 'customer_name', 'invoice_num', 'item_skus', 'image_url'],
            'keys' => [],
            'excluded_keys' => [],
            'query' => [],
        ])->assertOk()->streamedContent();

        $withoutBom = substr($csv, 3);
        $lines = array_values(array_filter(explode("\n", trim($withoutBom))));
        $this->assertCount(2, $lines);
        $this->assertSame('ORD-EMPTY,,,,', $lines[1]);

        // Empty lookup sheet (0 rows) still creates worksheet without broken $A$2:$A$1 dataValidation
        $emptyLookupDriver = (new OpenSpoutXlsxDriver)
            ->withOptions([
                'sheet_name' => 'Orders',
                'column_keys' => ['order_number', 'team_id'],
                'lookup_sheets' => [
                    XlsxLookupSheet::make('team_id', 'Teams', []),
                ],
            ]);

        $tempPath = tempnam(sys_get_temp_dir(), 'tabula_empty_lkp_').'.xlsx';

        try {
            $emptyLookupDriver->writeToFile($tempPath, ['Order #', 'Team'], [['ORD-EMPTY', null]]);
            $this->assertSame(['Orders', 'Ref_Teams'], $this->readXlsxSheetNames($tempPath));

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tempPath) === true);
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            $this->assertIsString($xml);
            $this->assertStringNotContainsString('<dataValidations', $xml);
        } finally {
            @unlink($tempPath);
        }
    }

    public function test_import_template_xlsx_and_multisheet_import_preview_reads_only_first_sheet(): void
    {
        ExpRelTeam::create(['name' => 'Alpha Team']);
        ExpRelTeam::create(['name' => 'Beta Team']);

        Route::table('/rel-imports', ExpRelOrdersImportTable::class)->name('rel.imports');
        Route::table('/rel-csv-only-imports', ExpRelCsvOnlyImportTable::class)->name('rel.csv_only_imports');

        // Reject ?format=xlsx with 422 when xlsx is not enabled on ImportConfig
        $this->getJson('/rel-csv-only-imports/import/template?format=xlsx')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['format']);

        // Default CSV template still works
        $csvTpl = $this->get('/rel-imports/import/template')->assertOk()->streamedContent();
        $this->assertStringContainsString('order_number,team_id,status', $csvTpl);

        // ?format=xlsx streams multi-sheet XLSX template with Ref_* lookups & OOXML dropdowns
        $xlsxRes = $this->get('/rel-imports/import/template?format=xlsx')->assertOk();
        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $xlsxRes->headers->get('Content-Type'),
        );
        $this->assertStringContainsString(
            'exp_rel_orders_import-import-template.xlsx',
            (string) $xlsxRes->headers->get('Content-Disposition'),
        );

        $tplPath = tempnam(sys_get_temp_dir(), 'tabula_imp_tpl_').'.xlsx';
        file_put_contents($tplPath, $xlsxRes->streamedContent());

        try {
            $sheetNames = $this->readXlsxSheetNames($tplPath);
            $this->assertSame(['Exp Rel Orders Import', 'Ref_Teams', 'Ref_Status'], $sheetNames);

            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tplPath) === true);
            $sheet1Xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            $this->assertIsString($sheet1Xml);
            $this->assertStringContainsString('<dataValidations count="2">', $sheet1Xml);
            $this->assertStringContainsString('sqref="B2:B1001"', $sheet1Xml);
            $this->assertStringContainsString('sqref="C2:C1001"', $sheet1Xml);
            $this->assertStringContainsString("'Ref_Teams'!\$A\$2:\$A\$3", $sheet1Xml);
            $this->assertStringContainsString("'Ref_Status'!\$A\$2:\$A\$3", $sheet1Xml);

            // Re-uploading the multi-sheet XLSX template to ImportPreviewService reads ONLY Sheet 1 (the 1 example row) and ignores Ref_* sheets!
            $uploaded = new UploadedFile(
                path: $tplPath,
                originalName: 'template.xlsx',
                mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                test: true,
            );

            $preview = $this->postJson('/rel-imports/import/preview', [
                'file' => $uploaded,
            ])->assertOk();

            $preview->assertJsonPath('total_rows', 1)
                ->assertJsonPath('valid_rows', 1)
                ->assertJsonPath('invalid_rows', 0)
                ->assertJsonPath('sample_rows.0.order_number', 'ORD-EXAMPLE')
                ->assertJsonPath('sample_rows.0.status', 'pending');
        } finally {
            @unlink($tplPath);
        }
    }

    /**
     * @return list<string>
     */
    private function readXlsxSheetNames(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $names = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $names[] = $sheet->getName();
            }
        } finally {
            $reader->close();
        }

        return $names;
    }

    /**
     * @return array{0: list<int>}
     */
    private function seedRichRelationalDataset(int $count, int $startOffset = 1): array
    {
        $country = ExpRelCountry::firstOrCreate(['code' => 'CA'], ['name' => 'Canada']);
        $team = ExpRelTeam::firstOrCreate(['name' => 'Team Alpha']);
        $product1 = ExpRelProduct::firstOrCreate(['sku' => 'PROD-1'], ['name' => 'Widget']);
        $product2 = ExpRelProduct::firstOrCreate(['sku' => 'PROD-2'], ['name' => 'Gadget']);
        $tag1 = ExpRelTag::firstOrCreate(['name' => 'Priority']);
        $tag2 = ExpRelTag::firstOrCreate(['name' => 'Express']);
        $morphTag1 = ExpRelMorphTag::firstOrCreate(['name' => 'hot']);
        $morphTag2 = ExpRelMorphTag::firstOrCreate(['name' => 'fragile']);

        $ids = [];

        for ($i = $startOffset; $i < $startOffset + $count; $i++) {
            $customer = ExpRelCustomer::create([
                'country_id' => $country->id,
                'name' => 'Alice '.$i,
                'email' => "alice{$i}@example.test",
            ]);

            $order = ExpRelOrder::create([
                'team_id' => $team->id,
                'customer_id' => $customer->id,
                'order_number' => 'ORD-'.$i,
                'status' => $i % 2 === 1 ? 'pending' : 'completed',
                'tier' => $i % 2 === 1 ? 'gold' : 'silver',
                'payload' => ['items' => [['code' => 'J-'.$i]]],
            ]);
            $ids[] = $order->id;

            $invoice = ExpRelInvoice::create([
                'order_id' => $order->id,
                'invoice_number' => 'INV-'.$i,
            ]);

            ExpRelShipment::create([
                'invoice_id' => $invoice->id,
                'tracking_code' => 'TRK-'.$i,
            ]);

            $project = ExpRelProject::create([
                'order_id' => $order->id,
                'name' => 'Project '.$i,
            ]);
            ExpRelDeployment::create(['project_id' => $project->id, 'version' => 'v1.0']);
            ExpRelDeployment::create(['project_id' => $project->id, 'version' => 'v1.1']);

            ExpRelOrderItem::create([
                'order_id' => $order->id,
                'product_id' => $product1->id,
                'sku' => $i === 1 ? '=cmd|calc' : "SKU-{$i}-A",
                'qty' => 1,
            ]);
            ExpRelOrderItem::create([
                'order_id' => $order->id,
                'product_id' => $product2->id,
                'sku' => "SKU-{$i}-B",
                'qty' => 2,
            ]);

            $order->tags()->attach([
                $tag1->id => ['role' => 'primary'],
                $tag2->id => ['role' => 'secondary'],
            ]);

            ExpRelImage::create([
                'imageable_type' => ExpRelOrder::class,
                'imageable_id' => $order->id,
                'url' => "https://cdn.example.test/{$i}.png",
            ]);

            ExpRelComment::create([
                'commentable_type' => ExpRelOrder::class,
                'commentable_id' => $order->id,
                'body' => $i === 1 ? '+bad-formula' : "Note {$i}",
            ]);

            // Mix a second MorphTo target type without a customer() relation
            if ($i === 1) {
                ExpRelComment::create([
                    'commentable_type' => ExpRelProduct::class,
                    'commentable_id' => $product1->id,
                    'body' => 'Product feedback',
                ]);
            }

            $order->morphTags()->attach([
                $morphTag1->id => ['weight' => 90],
                $morphTag2->id => ['weight' => 50],
            ]);
        }

        return [$ids];
    }

    private function createRelationalSchema(): void
    {
        Schema::dropAllTables();

        Schema::create('rel_countries', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code');
            $table->timestamps();
        });

        Schema::create('rel_customers', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('country_id')->nullable()->constrained('rel_countries')->nullOnDelete();
            $table->string('name');
            $table->string('email');
            $table->timestamps();
        });

        Schema::create('rel_teams', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('rel_products', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('sku');
            $table->timestamps();
        });

        Schema::create('rel_orders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained('rel_teams')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('rel_customers')->nullOnDelete();
            $table->string('order_number');
            $table->string('status')->default('pending');
            $table->string('tier')->default('gold');
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::create('rel_invoices', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('rel_orders')->cascadeOnDelete();
            $table->string('invoice_number');
            $table->timestamps();
        });

        Schema::create('rel_shipments', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_id')->constrained('rel_invoices')->cascadeOnDelete();
            $table->string('tracking_code');
            $table->timestamps();
        });

        Schema::create('rel_projects', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('rel_orders')->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('rel_deployments', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('rel_projects')->cascadeOnDelete();
            $table->string('version');
            $table->timestamps();
        });

        Schema::create('rel_order_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('rel_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('rel_products')->cascadeOnDelete();
            $table->string('sku');
            $table->integer('qty')->default(1);
            $table->timestamps();
        });

        Schema::create('rel_tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('rel_order_tag', static function (Blueprint $table): void {
            $table->foreignId('order_id')->constrained('rel_orders')->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('rel_tags')->cascadeOnDelete();
            $table->string('role');
        });

        Schema::create('rel_images', static function (Blueprint $table): void {
            $table->id();
            $table->string('imageable_type');
            $table->unsignedBigInteger('imageable_id');
            $table->string('url');
            $table->timestamps();
        });

        Schema::create('rel_comments', static function (Blueprint $table): void {
            $table->id();
            $table->string('commentable_type');
            $table->unsignedBigInteger('commentable_id');
            $table->string('body');
            $table->timestamps();
        });

        Schema::create('rel_morph_tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('rel_taggables', static function (Blueprint $table): void {
            $table->foreignId('morph_tag_id')->constrained('rel_morph_tags')->cascadeOnDelete();
            $table->string('taggable_type');
            $table->unsignedBigInteger('taggable_id');
            $table->integer('weight')->default(1);
        });
    }
}

enum ExpRelTierEnum: string
{
    case Gold = 'gold';
    case Silver = 'silver';
}

enum ExpRelUnitEnum
{
    case Standard;
}

final class ExpRelCountry extends Model
{
    protected $table = 'rel_countries';

    protected $guarded = [];
}

final class ExpRelCustomer extends Model
{
    protected $table = 'rel_customers';

    protected $guarded = [];

    /**
     * @return BelongsTo<ExpRelCountry, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(ExpRelCountry::class, 'country_id');
    }
}

final class ExpRelTeam extends Model
{
    protected $table = 'rel_teams';

    protected $guarded = [];
}

final class ExpRelProduct extends Model
{
    protected $table = 'rel_products';

    protected $guarded = [];

    /**
     * @return BelongsToMany<ExpRelTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ExpRelTag::class, 'rel_order_tag', 'order_id', 'tag_id');
    }
}

final class ExpRelInvoice extends Model
{
    protected $table = 'rel_invoices';

    protected $guarded = [];
}

final class ExpRelShipment extends Model
{
    protected $table = 'rel_shipments';

    protected $guarded = [];
}

final class ExpRelProject extends Model
{
    protected $table = 'rel_projects';

    protected $guarded = [];
}

final class ExpRelDeployment extends Model
{
    protected $table = 'rel_deployments';

    protected $guarded = [];
}

final class ExpRelOrderItem extends Model
{
    protected $table = 'rel_order_items';

    protected $guarded = [];

    /**
     * @return BelongsTo<ExpRelProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(ExpRelProduct::class, 'product_id');
    }

    /**
     * @return BelongsToMany<ExpRelTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ExpRelTag::class, 'rel_order_tag', 'order_id', 'tag_id', 'order_id');
    }
}

final class ExpRelTag extends Model
{
    protected $table = 'rel_tags';

    protected $guarded = [];
}

final class ExpRelImage extends Model
{
    protected $table = 'rel_images';

    protected $guarded = [];
}

final class ExpRelComment extends Model
{
    protected $table = 'rel_comments';

    protected $guarded = [];

    /**
     * @return MorphTo<Model, $this>
     */
    public function commentable(): MorphTo
    {
        return $this->morphTo();
    }
}

final class ExpRelMorphTag extends Model
{
    protected $table = 'rel_morph_tags';

    protected $guarded = [];

    /**
     * @return MorphToMany<ExpRelOrder, $this>
     */
    public function orders(): MorphToMany
    {
        return $this->morphedByMany(ExpRelOrder::class, 'taggable', 'rel_taggables', 'morph_tag_id', 'taggable_id');
    }
}

final class ExpRelOrder extends Model
{
    protected $table = 'rel_orders';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    /**
     * @return BelongsTo<ExpRelTeam, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(ExpRelTeam::class, 'team_id');
    }

    /**
     * @return BelongsTo<ExpRelCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(ExpRelCustomer::class, 'customer_id');
    }

    /**
     * @return HasOne<ExpRelInvoice, $this>
     */
    public function invoice(): HasOne
    {
        return $this->hasOne(ExpRelInvoice::class, 'order_id');
    }

    /**
     * @return HasMany<ExpRelOrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(ExpRelOrderItem::class, 'order_id');
    }

    /**
     * @return BelongsToMany<ExpRelTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ExpRelTag::class, 'rel_order_tag', 'order_id', 'tag_id')->withPivot('role');
    }

    /**
     * @return HasOneThrough<ExpRelShipment, ExpRelInvoice, $this>
     */
    public function latestShipment(): HasOneThrough
    {
        return $this->hasOneThrough(ExpRelShipment::class, ExpRelInvoice::class, 'order_id', 'invoice_id');
    }

    /**
     * @return HasManyThrough<ExpRelDeployment, ExpRelProject, $this>
     */
    public function deployments(): HasManyThrough
    {
        return $this->hasManyThrough(ExpRelDeployment::class, ExpRelProject::class, 'order_id', 'project_id');
    }

    /**
     * @return MorphOne<ExpRelImage, $this>
     */
    public function image(): MorphOne
    {
        return $this->morphOne(ExpRelImage::class, 'imageable');
    }

    /**
     * @return MorphMany<ExpRelComment, $this>
     */
    public function comments(): MorphMany
    {
        return $this->morphMany(ExpRelComment::class, 'commentable');
    }

    /**
     * @return MorphToMany<ExpRelMorphTag, $this>
     */
    public function morphTags(): MorphToMany
    {
        return $this->morphToMany(ExpRelMorphTag::class, 'taggable', 'rel_taggables', 'taggable_id', 'morph_tag_id')->withPivot('weight');
    }
}

final class ExpRelOrdersExportTable extends AbstractTable
{
    public static ExecutionMode $executionMode = ExecutionMode::Sync;

    public function query(): Builder
    {
        return ExpRelOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('team_id', 'Team')->component(SelectCell::make()->options([
                '1' => 'Team Alpha',
            ])),
            TextColumn::make('status', 'Status')->component(SelectCell::make()->options([
                'pending' => 'Pending',
                'completed' => 'Completed',
            ])),
            TextColumn::make('customer_name', 'Customer')->attribute('customer.name'),
            TextColumn::make('customer_country', 'Country')->attribute('customer.country.name'),
            TextColumn::make('invoice_num', 'Invoice')->attribute('invoice.invoice_number'),
            TextColumn::make('item_skus', 'Item SKUs')->attribute('items.*.sku'),
            TextColumn::make('item_products', 'Products')->attribute('items.*.product.name')->exportSeparator(' | '),
            Column::make('tags_list', 'Tag Pills')->attribute('tags')->with('tags')->component(TagListCell::make()),
            TextColumn::make('tag_names', 'Tags')->attribute('tags.*.name'),
            TextColumn::make('tag_roles', 'Tag Roles')->attribute('tags.*.pivot.role'),
            TextColumn::make('nested_item_tags', 'Nested Tags')->attribute('items.*.tags.*.name'),
            TextColumn::make('shipment_code', 'Tracking')->attribute('latestShipment.tracking_code'),
            TextColumn::make('deployments', 'Deployments')->attribute('deployments.*.version'),
            TextColumn::make('image_url', 'Image')->attribute('image.url'),
            TextColumn::make('comment_bodies', 'Comments')->attribute('comments.*.body'),
            TextColumn::make('morph_tag_names', 'Morph Tags')->attribute('morphTags.*.name'),
            TextColumn::make('morph_tag_weights', 'Morph Weights')->attribute('morphTags.*.pivot.weight'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(self::$executionMode)
            ->lookupSheet(static fn (): XlsxLookupSheet => XlsxLookupSheet::fromQuery(
                columnKey: 'team_id',
                sheetName: 'Teams',
                query: ExpRelTeam::query(),
                valueColumn: 'id',
                labelColumn: 'name',
            ));
    }
}

final class ExpRelCommentsMorphToTable extends AbstractTable
{
    public function query(): Builder
    {
        return ExpRelComment::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('body', 'Body'),
            TextColumn::make('target_order', 'Order #')->attribute('commentable.order_number'),
            TextColumn::make('target_customer', 'Customer')
                ->attribute('commentable.customer.name')
                ->withMorph('commentable', [ExpRelOrder::class => ['customer']]),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync);
    }
}

final class ExpRelMorphTagsExportTable extends AbstractTable
{
    public function query(): Builder
    {
        return ExpRelMorphTag::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('name', 'Tag'),
            TextColumn::make('linked_orders', 'Orders')->attribute('orders.*.order_number'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync);
    }
}

final class ExpRelOrdersClosureGuardTable extends AbstractTable
{
    public static bool $lookupExecuted = false;

    public function query(): Builder
    {
        return ExpRelOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('team_id', 'Team'),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->mode(ExecutionMode::Sync)
            ->lookupSheet(static function (): XlsxLookupSheet {
                self::$lookupExecuted = true;

                return XlsxLookupSheet::fromQuery(
                    columnKey: 'team_id',
                    sheetName: 'Teams',
                    query: ExpRelTeam::query(),
                    valueColumn: 'id',
                    labelColumn: 'name',
                );
            });
    }
}

final class ExpRelOrdersXlsxDropdownTable extends AbstractTable
{
    public function query(): Builder
    {
        return ExpRelOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('team_id', 'Team'),
            TextColumn::make('tag_names', 'Tags')->attribute('tags.*.name'),
            TextColumn::make('status', 'Status')->component(SelectCell::make()->options([
                'pending' => 'Pending',
                'completed' => 'Completed',
            ])),
            EnumColumn::make('tier', 'Tier')->enum(ExpRelTierEnum::class),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['xlsx'])
            ->mode(ExecutionMode::Sync)
            ->withMetadataHeader(true)
            ->lookupSheets([
                XlsxLookupSheet::make(
                    columnKey: 'team_id',
                    sheetName: "Team's Roster",
                    options: [
                        '=EvilTeam' => 'Team Alpha',
                        '2' => 'Team Beta',
                    ],
                    maxValidationRows: 3,
                ),
                XlsxLookupSheet::make(
                    columnKey: 'tag_names',
                    sheetName: 'Tags',
                    options: ['Priority', 'Express'],
                    allowMultiple: true,
                ),
            ]);
    }
}

final class ExpRelOrdersImportTable extends AbstractTable
{
    public function query(): Builder
    {
        return ExpRelOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('team_id', 'Team'),
            TextColumn::make('status', 'Status')->component(SelectCell::make()->options([
                'pending' => 'Pending',
                'completed' => 'Completed',
            ])),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv', 'xlsx'])
            ->columns([
                ImportColumn::make('order_number')->required()->example('ORD-EXAMPLE'),
                ImportColumn::make('team_id')->nullable()->example(1),
                ImportColumn::make('status')->required()->example('pending'),
            ])
            ->lookupSheet(static fn (): XlsxLookupSheet => XlsxLookupSheet::fromQuery(
                columnKey: 'team_id',
                sheetName: 'Teams',
                query: ExpRelTeam::query(),
                valueColumn: 'id',
                labelColumn: 'name',
            ));
    }
}

final class ExpRelCsvOnlyImportTable extends AbstractTable
{
    public function query(): Builder
    {
        return ExpRelOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
        ];
    }

    public function import(): ?ImportConfig
    {
        return ImportConfig::make()
            ->formats(['csv'])
            ->columns([
                ImportColumn::make('order_number')->required(),
            ]);
    }
}

final class ExpRelListingWildcardOrdersTable extends AbstractTable
{
    public function query(): Builder
    {
        return ExpRelOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            TextColumn::make('item_skus', 'Item SKUs')->attribute('items.*.sku'),
            TextColumn::make('customer_name', 'Customer')->attribute('customer.name')->with('customer'),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([1, 10, 25])->defaultPerPage(10);
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync);
    }
}
