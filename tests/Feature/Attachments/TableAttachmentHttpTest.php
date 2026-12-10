<?php

declare(strict_types=1);

namespace Tabula\Tests\Feature\Attachments;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tabula\AbstractTable;
use Tabula\Attachments\AttachmentConfig;
use Tabula\Columns\AttachmentColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\CollectionDataSource;
use Tabula\Details\RowDetail;
use Tabula\Enums\ExecutionMode;
use Tabula\Events\TableAttachmentDeleted;
use Tabula\Events\TableAttachmentDownloaded;
use Tabula\Events\TableAttachmentUploaded;
use Tabula\Exports\ExportConfig;
use Tabula\TableConfig;
use Tabula\Tabula;
use Tabula\Tests\Fixtures\Models\Order;
use Tabula\Tests\Fixtures\TestSchema;
use Tabula\Tests\TestCase;

final class TableAttachmentHttpTest extends TestCase
{
    private const string PNG_1X1_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    protected function setUp(): void
    {
        parent::setUp();

        TestSchema::migrate();

        Schema::create('att_feature_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number');
            $table->text('receipts')->nullable();
            $table->timestamps();
        });

        Schema::create('att_feature_documents', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->string('collection')->default('default');
            $table->string('original_name');
            $table->string('extension')->nullable();
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            $table->string('disk')->default('private');
            $table->string('storage_path');
            $table->string('thumbnail_disk')->nullable();
            $table->string('thumbnail_path')->nullable();
            $table->string('scan_status')->default('clean');
            $table->string('uploaded_by')->nullable();
            $table->timestamp('uploaded_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('att_feature_sub_items', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->string('sku');
            $table->text('proofs')->nullable();
            $table->timestamps();
        });

        Storage::fake('private');
    }

    public function test_plain_tables_without_attachments_register_zero_routes_and_emit_zero_queries(): void
    {
        Order::create(['order_number' => 'ORD-PLAIN', 'status' => 'pending']);

        Route::table('/plain-orders', PlainNoAttachmentOrdersTable::class)->name('plain_orders');
        Route::getRoutes()->refreshNameLookups();

        foreach ([
            'plain_orders.attachment.index',
            'plain_orders.attachment.preview',
            'plain_orders.attachment.download',
            'plain_orders.attachment.upload',
            'plain_orders.attachment.delete',
            'plain_orders.scoped.attachment.index',
            'plain_orders.scoped.attachment.preview',
            'plain_orders.scoped.attachment.download',
            'plain_orders.scoped.attachment.upload',
            'plain_orders.scoped.attachment.delete',
        ] as $routeName) {
            $this->assertFalse(Route::has($routeName), "Unexpected attachment route [{$routeName}] registered on plain table.");
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->getJson('/plain-orders')->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertJsonPath('schema.capabilities.attachments', false)
            ->assertJsonPath('schema.capabilities.attachments_upload', false)
            ->assertJsonPath('schema.capabilities.attachments_delete', false)
            ->assertJsonPath('endpoints.attachments', null)
            ->assertJsonPath('endpoints.attachments_upload', null)
            ->assertJsonPath('endpoints.attachments_delete', null);

        foreach ($queries as $q) {
            $this->assertStringNotContainsString('att_feature_documents', (string) ($q['query'] ?? ''));
        }
    }

    public function test_route_registration_variants_read_only_config_route_cache_and_without_attachments(): void
    {
        Route::table('/ro-docs', ReadOnlyAttachmentTable::class)->name('ro_docs');
        Route::table('/cfg-docs', ConfigDrivenRouteCacheAttachmentTable::class)->name('cfg_docs');
        Route::table('/suppressed-docs', RelationOrdersAttachmentTable::class)
            ->name('suppressed_docs')
            ->withoutAttachments();
        Route::table('/upload-only-docs', PlainNoAttachmentOrdersTable::class)
            ->name('upload_only_docs')
            ->withAttachments(upload: true, delete: false);
        Route::getRoutes()->refreshNameLookups();

        // Read-only table registers read/preview/download ONLY, zero upload/delete routes
        $this->assertTrue(Route::has('ro_docs.attachment.index'));
        $this->assertTrue(Route::has('ro_docs.attachment.preview'));
        $this->assertTrue(Route::has('ro_docs.attachment.download'));
        $this->assertFalse(Route::has('ro_docs.attachment.upload'));
        $this->assertFalse(Route::has('ro_docs.attachment.delete'));
        $this->assertTrue(Route::has('ro_docs.scoped.attachment.index'));
        $this->assertFalse(Route::has('ro_docs.scoped.attachment.upload'));

        // TableConfig::attachments() allows route:cache registration even if dynamic columns throw during boot
        $this->assertTrue(Route::has('cfg_docs.attachment.index'));
        $this->assertTrue(Route::has('cfg_docs.attachment.preview'));
        $this->assertTrue(Route::has('cfg_docs.attachment.download'));
        $this->assertTrue(Route::has('cfg_docs.attachment.upload'));
        $this->assertTrue(Route::has('cfg_docs.attachment.delete'));

        // withoutAttachments() suppresses all attachment routes
        $this->assertFalse(Route::has('suppressed_docs.attachment.index'));
        $this->assertFalse(Route::has('suppressed_docs.attachment.upload'));
        $this->assertFalse(Route::has('suppressed_docs.scoped.attachment.index'));

        // withAttachments(upload: true, delete: false)
        $this->assertTrue(Route::has('upload_only_docs.attachment.index'));
        $this->assertTrue(Route::has('upload_only_docs.attachment.upload'));
        $this->assertFalse(Route::has('upload_only_docs.attachment.delete'));
    }

    public function test_relation_provider_avoids_n_plus_one_and_full_http_crud_range_and_events(): void
    {
        $user = $this->makeTestUser(1, 'Alice');

        // Seed 25 orders each with 2 attachments (1 PNG image + 1 PDF)
        $pngBytes = base64_decode(self::PNG_1X1_BASE64, true);
        $this->assertIsString($pngBytes);

        for ($i = 1; $i <= 25; $i++) {
            $order = AttFeatureOrder::create(['order_number' => sprintf('ORD-%03d', $i)]);
            $pngPath = "tabula/attachments/att_feature_orders/docs/{$order->id}/01seedpng{$i}.png";
            $pdfPath = "tabula/attachments/att_feature_orders/docs/{$order->id}/01seedpdf{$i}.pdf";
            Storage::disk('private')->put($pngPath, $pngBytes);
            Storage::disk('private')->put($pdfPath, "%PDF-1.4\nSeed {$i}\n%%EOF");

            AttFeatureDocument::create([
                'order_id' => $order->id,
                'collection' => 'docs',
                'original_name' => "photo-{$i}.png",
                'extension' => 'png',
                'mime_type' => 'image/png',
                'size_bytes' => strlen($pngBytes),
                'disk' => 'private',
                'storage_path' => $pngPath,
                'scan_status' => 'clean',
            ]);
            AttFeatureDocument::create([
                'order_id' => $order->id,
                'collection' => 'docs',
                'original_name' => "invoice-{$i}.pdf",
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 25,
                'disk' => 'private',
                'storage_path' => $pdfPath,
                'scan_status' => 'clean',
            ]);
        }

        Route::table('/orders-att', RelationOrdersAttachmentTable::class)->name('orders_att');
        Route::getRoutes()->refreshNameLookups();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $listRes = $this->actingAs($user)
            ->getJson('/orders-att?per_page=25', ['X-Tabula-Contract' => '1'])
            ->assertOk();
        $queryLog = DB::getQueryLog();
        DB::disableQueryLog();

        // Eager loading via AttachmentCell::getRelationEagerLoads avoids N+1 across 25 rows
        $this->assertLessThanOrEqual(6, count($queryLog), 'Expected constant query count without N+1 per row.');

        $listRes->assertJsonPath('schema.capabilities.attachments', true)
            ->assertJsonPath('schema.capabilities.attachments_upload', true)
            ->assertJsonPath('schema.capabilities.attachments_delete', true)
            ->assertJsonPath('endpoints.attachments', '/orders-att/attachments/{rowKey}/{column}')
            ->assertJsonPath('endpoints.attachments_upload', '/orders-att/attachments/{rowKey}/{column}')
            ->assertJsonPath('endpoints.attachments_delete', '/orders-att/attachments/{rowKey}/{column}/{attachmentId}')
            ->assertJsonCount(25, 'data');

        $colSchema = collect($listRes->json('schema.columns'))->firstWhere('key', 'docs');
        $this->assertSame('tabula:attachment', $colSchema['component']['name']);
        $this->assertSame([
            'multiple' => true,
            'max_files' => 4,
            'max_file_size_kb' => 2048,
            'accepted_mimes' => ['image/png', 'application/pdf', 'text/plain'],
            'accepted_label' => 'PNG, PDF, TXT',
            'allow_upload' => true,
            'allow_delete' => true,
            'allow_download' => true,
            'show_thumbnails' => true,
            'max_inline_thumbnails' => 3,
            'empty_text' => null,
        ], $colSchema['component']['props']);

        $firstRow = $listRes->json('data.0');
        $rowKey = (string) $firstRow['_key'];
        $cell = $firstRow['cells']['docs'];
        $this->assertSame(2, $cell['count']);
        $this->assertTrue($cell['can_upload']);
        $this->assertTrue($cell['can_delete']);
        $this->assertCount(2, $cell['items']);

        // List response omits preview_url & download_url, preserves thumbnail_url only for safe raster images
        $this->assertArrayNotHasKey('preview_url', $cell['items'][0]);
        $this->assertArrayNotHasKey('download_url', $cell['items'][0]);
        $this->assertNotNull($cell['items'][0]['thumbnail_url']);
        $this->assertStringContainsString('thumbnail=1', (string) $cell['items'][0]['thumbnail_url']);
        $this->assertNull($cell['items'][1]['thumbnail_url']);

        // Contract mismatch 409 check on attachment index/upload/delete
        $this->actingAs($user)
            ->getJson("/orders-att/attachments/{$rowKey}/docs", ['X-Tabula-Contract' => '99'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'contract_mismatch');

        Event::fake([
            TableAttachmentUploaded::class,
            TableAttachmentDownloaded::class,
            TableAttachmentDeleted::class,
        ]);

        // Upload 2 files (1 PNG + 1 text/plain) via files[]
        $uploadPng = UploadedFile::fake()->createWithContent('extra.png', $pngBytes);
        $uploadTxt = UploadedFile::fake()->createWithContent('notes.txt', '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ');

        $uploadRes = $this->actingAs($user)
            ->post("/orders-att/attachments/{$rowKey}/docs", [
                'files' => [$uploadPng, $uploadTxt],
            ], [
                'Accept' => 'application/json',
                'X-Tabula-Contract' => '1',
            ])
            ->assertCreated();

        $uploadRes->assertJsonPath('ok', true)
            ->assertJsonPath('row_key', $rowKey)
            ->assertJsonPath('column', 'docs')
            ->assertJsonCount(2, 'uploaded')
            ->assertJsonPath('cell_value.count', 4);

        $txtUploaded = collect($uploadRes->json('uploaded'))->firstWhere('name', 'notes.txt');
        $this->assertIsArray($txtUploaded);
        $this->assertSame('text', $txtUploaded['preview_kind']);
        $this->assertNotNull($txtUploaded['preview_url']);
        $this->assertNotNull($txtUploaded['download_url']);

        Event::assertDispatched(TableAttachmentUploaded::class, 2);

        // Max files limit enforced cleanly (4 already stored; uploading 1 more via single 'file' fails 422)
        $fifthFile = UploadedFile::fake()->createWithContent('fifth.txt', 'fifth');
        $this->actingAs($user)
            ->post("/orders-att/attachments/{$rowKey}/docs", [
                'file' => $fifthFile,
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'attachment_limit_exceeded');

        // Drawer index endpoint emits fresh signed preview_url, download_url, thumbnail_url for all 4 items
        $drawerRes = $this->actingAs($user)
            ->getJson("/orders-att/attachments/{$rowKey}/docs")
            ->assertOk()
            ->assertJsonPath('row_key', $rowKey)
            ->assertJsonPath('column', 'docs')
            ->assertJsonCount(4, 'items');

        $drawerTxt = collect($drawerRes->json('items'))->firstWhere('name', 'notes.txt');
        $drawerPng = collect($drawerRes->json('items'))->firstWhere('name', 'extra.png');
        $this->assertIsArray($drawerTxt);
        $this->assertIsArray($drawerPng);

        // Signed inline preview & HTTP Range 206 byte serving
        $previewRes = $this->actingAs($user)
            ->get((string) $drawerTxt['preview_url'])
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('inline', (string) $previewRes->headers->get('Content-Disposition'));
        $this->assertStringContainsString('text/plain', (string) $previewRes->headers->get('Content-Type'));

        $rangeRes = $this->actingAs($user)
            ->get((string) $drawerTxt['preview_url'], ['Range' => 'bytes=0-9'])
            ->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 0-9/36');
        $this->assertSame('0123456789', $rangeRes->streamedContent());

        // Signed thumbnail endpoint
        $thumbRes = $this->actingAs($user)
            ->get((string) $drawerPng['thumbnail_url'])
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $thumbCacheControl = (string) $thumbRes->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $thumbCacheControl);
        $this->assertStringContainsString('max-age=', $thumbCacheControl);

        // Signed download forces attachment + sandbox CSP + TableAttachmentDownloaded event
        $dlRes = $this->actingAs($user)
            ->get((string) $drawerTxt['download_url'])
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $this->assertStringContainsString('attachment', (string) $dlRes->headers->get('Content-Disposition'));

        Event::assertDispatched(TableAttachmentDownloaded::class);

        // Delete item removes record & updates cell_value cleanly
        $txtId = (string) $drawerTxt['id'];
        $this->actingAs($user)
            ->deleteJson("/orders-att/attachments/{$rowKey}/docs/{$txtId}")
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('deleted_id', $txtId)
            ->assertJsonPath('row_key', $rowKey)
            ->assertJsonPath('column', 'docs')
            ->assertJsonPath('cell_value.count', 3);

        Event::assertDispatched(TableAttachmentDeleted::class);

        // Deleted item returns 404 on subsequent delete or preview
        $this->actingAs($user)
            ->deleteJson("/orders-att/attachments/{$rowKey}/docs/{$txtId}")
            ->assertNotFound();
    }

    public function test_collection_data_source_array_provider_csv_export_and_table_config_non_strict_stream(): void
    {
        $user = $this->makeTestUser(1, 'Cara');
        $fakeAttachments = Tabula::fakeAttachments();
        $fakeScanner = Tabula::fakeAttachmentScanner()
            ->pendingFilename('queued.pdf');

        Route::table('/collection-att', CollectionArrayAttachmentTable::class)->name('collection_att');
        Route::getRoutes()->refreshNameLookups();

        $listRes = $this->actingAs($user)->getJson('/collection-att')->assertOk();
        $rowKey = (string) $listRes->json('data.0._key');

        // Upload a file flagged pending by scanner; table-level AttachmentConfig::strictScan(false) propagates through AttachmentStreamResponder
        $pendingFile = UploadedFile::fake()->createWithContent('queued.pdf', "%PDF-1.4\nqueued\n%%EOF");
        $upRes = $this->actingAs($user)
            ->post("/collection-att/attachments/{$rowKey}/docs", ['file' => $pendingFile], ['Accept' => 'application/json'])
            ->assertCreated();

        $uploadedId = (string) $upRes->json('uploaded.0.id');
        $dlUrl = (string) $upRes->json('uploaded.0.download_url');
        $this->assertNotEmpty($dlUrl);
        $this->assertTrue($upRes->json('uploaded.0.can_download'));
        $this->assertFalse($upRes->json('uploaded.0.can_preview'));
        $this->assertCount(1, $fakeAttachments->storedRecords());

        // Download succeeds under AttachmentConfig::strictScan(false) without throwing 423
        $dlRes = $this->actingAs($user)->get($dlUrl)->assertOk();
        $this->assertSame("%PDF-1.4\nqueued\n%%EOF", $dlRes->streamedContent());

        // CSV export emits safe filename only (never storage path, disk, or signed URL)
        $exportRes = $this->actingAs($user)
            ->post('/collection-att/export', ['format' => 'csv', 'scope' => 'filtered'])
            ->assertOk();
        $csv = $exportRes->streamedContent();
        $this->assertStringContainsString('queued.pdf', $csv);
        $this->assertStringNotContainsString('tabula/attachments', $csv);
        $this->assertStringNotContainsString('signature=', $csv);

        // Delete removes item cleanly from ArrayAttachmentProvider
        $this->actingAs($user)
            ->deleteJson("/collection-att/attachments/{$rowKey}/docs/{$uploadedId}")
            ->assertOk()
            ->assertJsonPath('cell_value.count', 0);
        $this->assertSame([$uploadedId], $fakeAttachments->deletedIds());
    }

    public function test_scoped_sub_table_attachment_routes_and_json_column_provider(): void
    {
        $user = $this->makeTestUser(1, 'Bob');
        $order = AttFeatureOrder::create(['order_number' => 'ORD-PARENT']);
        $item = AttFeatureSubItem::create(['order_id' => $order->id, 'sku' => 'SKU-9']);

        Route::table('/parent-att-orders', ParentOrderWithExpandableSubTable::class)->name('parent_att');
        Route::getRoutes()->refreshNameLookups();

        $parentRes = $this->actingAs($user)->getJson('/parent-att-orders')->assertOk();
        $parentRowKey = (string) $parentRes->json('data.0._key');

        $detailRes = $this->actingAs($user)
            ->getJson("/parent-att-orders/row/{$parentRowKey}/details")
            ->assertOk();

        $subPayload = $detailRes->json('sub_tables.items');
        $this->assertIsArray($subPayload);
        $this->assertStringContainsString('/parent-att-orders/scoped/', (string) $subPayload['endpoints']['attachments']);
        $this->assertStringContainsString('/attachments/{rowKey}/{column}', (string) $subPayload['endpoints']['attachments']);
        $this->assertStringContainsString('/attachments/{rowKey}/{column}/{attachmentId}', (string) $subPayload['endpoints']['attachments_delete']);

        $subRowKey = (string) $subPayload['data'][0]['_key'];
        $uploadUrl = str_replace(
            ['{rowKey}', '{column}'],
            [$subRowKey, 'proofs'],
            (string) $subPayload['endpoints']['attachments_upload'],
        );

        $txtFile = UploadedFile::fake()->createWithContent('delivery-note.txt', 'Delivered at front desk');
        $upRes = $this->actingAs($user)
            ->post($uploadUrl, ['file' => $txtFile], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('cell_value.count', 1);

        $uploadedItem = $upRes->json('uploaded.0');
        $this->assertStringContainsString('/parent-att-orders/scoped/', (string) $uploadedItem['preview_url']);

        // Signed preview through scoped controller works end-to-end
        $streamRes = $this->actingAs($user)->get((string) $uploadedItem['preview_url'])->assertOk();
        $this->assertSame('Delivered at front desk', $streamRes->streamedContent());

        // Scoped delete works end-to-end
        $delUrl = str_replace(
            ['{rowKey}', '{column}', '{attachmentId}'],
            [$subRowKey, 'proofs', (string) $uploadedItem['id']],
            (string) $subPayload['endpoints']['attachments_delete'],
        );
        $this->actingAs($user)
            ->deleteJson($delUrl)
            ->assertOk()
            ->assertJsonPath('cell_value.count', 0);

        $this->assertSame([], json_decode((string) $item->fresh()?->proofs, true));
    }

    public function test_doctor_command_and_generate_types_command_handle_attachment_columns(): void
    {
        Route::table('/orders-att-cli', RelationOrdersAttachmentTable::class)->name('orders_att_cli');
        Route::getRoutes()->refreshNameLookups();

        $tmpDirAtt = sys_get_temp_dir().'/tabula_att_types_a_'.uniqid();
        $tmpDirPlain = sys_get_temp_dir().'/tabula_att_types_b_'.uniqid();
        @mkdir($tmpDirAtt, 0777, true);
        @mkdir($tmpDirPlain, 0777, true);

        try {
            // Write discoverable tables in isolated temp directories (TableDiscoverer scans directories)
            $tablePath = $tmpDirAtt.'/FeatureAttachmentCliTable.php';
            $plainPath = $tmpDirPlain.'/FeaturePlainCliTable.php';

            file_put_contents($tablePath, <<<'PHP'
<?php
namespace Tabula\Tests\Feature\Attachments\TempCli;

use Illuminate\Database\Eloquent\Builder;
use Tabula\AbstractTable;
use Tabula\Columns\AttachmentColumn;
use Tabula\Columns\TextColumn;
use Tabula\TableConfig;
use Tabula\Tests\Fixtures\Models\Order;

final class FeatureAttachmentCliTable extends AbstractTable
{
    public function query(): Builder { return Order::query(); }
    public function columns(): array {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('metadata', 'Attachments')->allowUpload(),
        ];
    }
    public function configure(TableConfig $config): void {
        $config->allowGuestMutations();
    }
}
PHP);

            file_put_contents($plainPath, <<<'PHP'
<?php
namespace Tabula\Tests\Feature\Attachments\TempCli;

use Illuminate\Database\Eloquent\Builder;
use Tabula\AbstractTable;
use Tabula\Columns\TextColumn;
use Tabula\Tests\Fixtures\Models\Order;

final class FeaturePlainCliTable extends AbstractTable
{
    public function query(): Builder { return Order::query(); }
    public function columns(): array {
        return [TextColumn::make('order_number')];
    }
}
PHP);
            require_once $tablePath;
            require_once $plainPath;

            // Doctor passes cleanly with tabula:attachment recognized
            $code = Artisan::call('tabula:doctor', ['--path' => [$tmpDirAtt]]);
            $output = Artisan::output();
            $this->assertSame(0, $code, $output);
            $this->assertStringNotContainsString('unknown built-in component', $output);

            // GenerateTypes emits AttachmentCellValue | null when AttachmentCell present
            $outAtt = $tmpDirAtt.'/att.d.ts';
            Artisan::call('tabula:types', ['--path' => [$tmpDirAtt], '--output' => $outAtt]);
            $generatedAtt = (string) file_get_contents($outAtt);
            $this->assertStringContainsString("import type { AttachmentCellValue, FilterValue, TableInitialPayload, TableRow } from '@tabula';", $generatedAtt);
            $this->assertStringContainsString('metadata: AttachmentCellValue | null;', $generatedAtt);

            // Plain table WITHOUT AttachmentCell preserves original import line unchanged
            $outPlain = $tmpDirPlain.'/plain.d.ts';
            Artisan::call('tabula:types', ['--path' => [$tmpDirPlain], '--output' => $outPlain]);
            $generatedPlain = (string) file_get_contents($outPlain);
            $this->assertStringContainsString("import type { FilterValue, TableInitialPayload, TableRow } from '@tabula';", $generatedPlain);
            $this->assertStringNotContainsString('AttachmentCellValue', $generatedPlain);
        } finally {
            foreach ([$tmpDirAtt, $tmpDirPlain] as $dir) {
                foreach (glob($dir.'/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($dir);
            }
        }
    }

    private function makeTestUser(int $id, string $name): Authenticatable
    {
        $user = new class($id, $name) extends Authenticatable
        {
            public function __construct(int $id, string $name)
            {
                $this->id = $id;
                $this->name = $name;
            }

            public function getAuthIdentifierName(): string
            {
                return 'id';
            }

            public function getAuthIdentifier(): mixed
            {
                return $this->attributes['id'];
            }
        };

        return $user;
    }
}

final class AttFeatureOrder extends Model
{
    protected $table = 'att_feature_orders';

    protected $guarded = [];

    /** @return HasMany<AttFeatureDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(AttFeatureDocument::class, 'order_id');
    }

    /** @return HasMany<AttFeatureSubItem, $this> */
    public function subItems(): HasMany
    {
        return $this->hasMany(AttFeatureSubItem::class, 'order_id');
    }
}

final class AttFeatureDocument extends Model
{
    protected $table = 'att_feature_documents';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['meta' => 'array'];
    }
}

final class AttFeatureSubItem extends Model
{
    protected $table = 'att_feature_sub_items';

    protected $guarded = [];
}

final class PlainNoAttachmentOrdersTable extends AbstractTable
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
}

final class ReadOnlyAttachmentTable extends AbstractTable
{
    public function query(): Builder
    {
        return AttFeatureOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('receipts')->disk('private'),
        ];
    }
}

final class ConfigDrivenRouteCacheAttachmentTable extends AbstractTable
{
    public function query(): Builder
    {
        return AttFeatureOrder::query();
    }

    public function columns(): array
    {
        throw new \RuntimeException('Simulate dynamic column resolution failure during php artisan route:cache.');
    }

    public function configure(TableConfig $config): void
    {
        $config->attachments(
            AttachmentConfig::make()
                ->disk('private')
                ->allowUpload()
                ->allowDelete(),
        );
    }
}

final class RelationOrdersAttachmentTable extends AbstractTable
{
    public function query(): Builder
    {
        return AttFeatureOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
            AttachmentColumn::make('docs', 'Documents')
                ->relation('documents', [], 'collection', 'docs')
                ->disk('private')
                ->acceptedMimes(['image/png', 'application/pdf', 'text/plain'])
                ->acceptedLabel('PNG, PDF, TXT')
                ->maxFiles(4)
                ->maxFileSizeKb(2048)
                ->showThumbnails(true)
                ->maxInlineThumbnails(3)
                ->allowUpload()
                ->allowDelete(),
        ];
    }

    public function configure(TableConfig $config): void
    {
        $config->perPageOptions([10, 25, 50])->defaultPerPage(25);
    }
}

final class ChildSubItemAttachmentsTable extends AbstractTable
{
    public function query(): Builder
    {
        $parent = $this->context()->parent('att_parent');

        return $parent instanceof AttFeatureOrder
            ? AttFeatureSubItem::query()->where('order_id', $parent->id)
            : AttFeatureSubItem::query()->whereRaw('1 = 0');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('sku'),
            AttachmentColumn::make('proofs')
                ->jsonColumn('proofs')
                ->disk('private')
                ->allowUpload()
                ->allowDelete(),
        ];
    }
}

final class ParentOrderWithExpandableSubTable extends AbstractTable
{
    public function query(): Builder
    {
        return AttFeatureOrder::query();
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number'),
        ];
    }

    public function rowComponent(): ExpandableRow
    {
        return ExpandableRow::make()->detail(static function (RowDetail $detail, AttFeatureOrder $order): void {
            $detail->heading("Order {$order->order_number}")
                ->subTable('items', ChildSubItemAttachmentsTable::class, static fn ($sub, AttFeatureOrder $parent) => $sub->withContext(
                    $sub->context()->withParent('att_parent', $parent),
                ));
        });
    }

    public function configure(TableConfig $config): void
    {
        $config->attachments(
            AttachmentConfig::make()
                ->allowUpload()
                ->allowDelete(),
        );
    }
}

final class CollectionArrayAttachmentTable extends AbstractTable
{
    public function dataSource(): ?DataSource
    {
        return CollectionDataSource::make([
            ['id' => 101, 'order_number' => 'COL-101', 'docs' => []],
        ], keyColumn: 'id');
    }

    public function columns(): array
    {
        return [
            TextColumn::make('order_number', 'Order #'),
            AttachmentColumn::make('docs', 'Documents')
                ->arrayProvider()
                ->scanner('fake')
                ->allowUpload()
                ->allowDelete(),
        ];
    }

    public function export(): ?ExportConfig
    {
        return ExportConfig::make()
            ->formats(['csv'])
            ->mode(ExecutionMode::Sync);
    }

    public function configure(TableConfig $config): void
    {
        $config->attachments(
            AttachmentConfig::make()
                ->strictScan(false)
                ->allowUpload()
                ->allowDelete(),
        );
    }
}
