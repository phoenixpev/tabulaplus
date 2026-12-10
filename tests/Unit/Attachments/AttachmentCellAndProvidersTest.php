<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Attachments;

use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEncryptedCollection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tabula\Attachments\AttachmentProviderManager;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Attachments\Providers\ArrayAttachmentProvider;
use Tabula\Attachments\Providers\JsonColumnAttachmentProvider;
use Tabula\Attachments\Providers\RelationAttachmentProvider;
use Tabula\Attachments\Providers\SpatieMediaLibraryAttachmentProvider;
use Tabula\Columns\AttachmentColumn;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Contracts\AttachmentProvider;
use Tabula\Enums\AttachmentScanStatus;
use Tabula\Tabula;
use Tabula\Tests\TestCase;

final class AttachmentCellAndProvidersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        Schema::create('att_unit_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number');
            $table->text('receipts')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('att_unit_documents', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->string('collection')->default('default');
            $table->string('original_name');
            $table->string('extension')->nullable();
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            $table->string('disk')->default('private');
            $table->string('storage_path');
            $table->string('scan_status')->default('clean');
            $table->timestamps();
        });

        Schema::create('att_unit_cast_orders', static function (Blueprint $table): void {
            $table->id();
            $table->string('order_number');
            $table->text('col_collection')->nullable();
            $table->text('col_object')->nullable();
            $table->text('col_unicode')->nullable();
            $table->text('col_as_array_object')->nullable();
            $table->text('col_as_collection')->nullable();
            $table->text('col_enc_collection')->nullable();
            $table->text('col_enc_object')->nullable();
            $table->text('col_enc_array_object')->nullable();
            $table->text('col_enc_as_collection')->nullable();
            $table->timestamps();
        });

        Schema::create('att_unit_uuid_documents', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('order_id');
            $table->string('original_name');
            $table->string('extension')->nullable();
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            $table->string('disk')->default('private');
            $table->string('storage_path');
            $table->string('scan_status')->default('clean');
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('att_unit_ulid_documents', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id');
            $table->string('ulid')->unique();
            $table->string('original_name');
            $table->string('extension')->nullable();
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            $table->string('disk')->default('private');
            $table->string('storage_path');
            $table->string('scan_status')->default('clean');
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Storage::fake('private');
    }

    public function test_attachment_column_and_cell_defaults_schema_props_and_safe_export_serialization(): void
    {
        $column = AttachmentColumn::make('receipts', 'Receipts')
            ->acceptedMimes(['application/pdf', 'image/png'])
            ->acceptedLabel('PDF or PNG')
            ->maxFiles(5)
            ->maxFileSizeKb(2048)
            ->showThumbnails(true)
            ->maxInlineThumbnails(2)
            ->emptyText('No files')
            ->allowUpload(true)
            ->allowDelete(true);

        $cell = $column->getComponent();
        $this->assertInstanceOf(AttachmentCell::class, $cell);
        $this->assertSame('tabula:attachment', $cell->component());
        $this->assertFalse($column->isSortable());
        $this->assertFalse($column->isSearchable());
        $this->assertFalse($column->isConditionallyFormattable());

        $request = Request::create('/orders');
        $props = $cell->schemaProps($request);

        $this->assertSame([
            'multiple' => true,
            'max_files' => 5,
            'max_file_size_kb' => 2048,
            'accepted_mimes' => ['application/pdf', 'image/png'],
            'accepted_label' => 'PDF or PNG',
            'allow_upload' => true,
            'allow_delete' => true,
            'allow_download' => true,
            'show_thumbnails' => true,
            'max_inline_thumbnails' => 2,
            'empty_text' => 'No files',
        ], $props);

        // Conditional formatting opt-in is explicitly rejected
        try {
            $column->allowConditionalFormatting(true);
            $this->fail('Expected InvalidArgumentException when enabling conditional formatting on AttachmentCell.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('AttachmentCell', $e->getMessage());
        }

        // Export serialization omits paths/disks/URLs and emits safe comma-separated filenames
        $row = new AttUnitOrder([
            'order_number' => 'ORD-1',
            'receipts' => [
                [
                    'id' => '01TEST1',
                    'name' => '../../secret/invoice-1.pdf',
                    'mime_type' => 'application/pdf',
                    'size_bytes' => 100,
                    'disk' => 'private',
                    'path' => 'tabula/attachments/orders/receipts/1/01TEST1.pdf',
                ],
                [
                    'id' => '01TEST2',
                    'name' => 'pod.png',
                    'mime_type' => 'image/png',
                    'size_bytes' => 200,
                    'disk' => 'private',
                    'path' => 'tabula/attachments/orders/receipts/1/01TEST2.png',
                ],
            ],
        ]);

        $exported = $column->formatForExport($row, $request);
        $this->assertSame('invoice-1.pdf, pod.png', $exported);
        $this->assertStringNotContainsString('tabula/attachments', (string) $exported);
        $this->assertStringNotContainsString('private', (string) $exported);
    }

    public function test_json_column_provider_full_lifecycle_and_orphan_cleanup_on_db_failure(): void
    {
        $order = AttUnitOrder::create(['order_number' => 'ORD-JSON']);
        $column = AttachmentColumn::make('receipts')->disk('private');
        /** @var AttachmentCell $cell */
        $cell = $column->getComponent();
        $provider = new JsonColumnAttachmentProvider;
        $request = Request::create('/orders');

        $this->assertSame([], $provider->eagerLoadRelations($column, $cell));
        $this->assertSame([], $provider->list($order, $column, $cell, $request));

        $file = UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\nhello\n%%EOF");
        $record = $provider->store($order, $file, [
            'id' => '01JSON1',
            'name' => 'invoice.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 20,
            'disk' => 'private',
            'directory' => 'tabula/attachments/orders/receipts/'.$order->id,
            'visibility' => 'private',
            'storage_filename' => '01JSON1.pdf',
            'scan_status' => AttachmentScanStatus::Clean,
            'thumbnail_disk' => null,
            'thumbnail_path' => null,
            'uploaded_by' => 'user:1',
            'uploaded_at' => '2026-12-09T12:00:00Z',
            'meta' => [],
        ], $column, $cell, $request);

        Storage::disk('private')->assertExists($record->path);

        $listed = $provider->list($order->fresh(), $column, $cell, $request);
        $this->assertCount(1, $listed);
        $this->assertSame('01JSON1', $listed[0]->id);
        $this->assertNotNull($provider->find($order->fresh(), '01JSON1', $column, $cell, $request));

        $stream = $provider->readStream($record, $column, $cell);
        $this->assertIsResource($stream);
        $this->assertSame("%PDF-1.4\nhello\n%%EOF", stream_get_contents($stream));
        fclose($stream);

        $this->assertTrue($provider->delete($order, $record, $column, $cell, $request));
        Storage::disk('private')->assertMissing($record->path);
        $this->assertSame([], $provider->list($order->fresh(), $column, $cell, $request));

        // Orphan cleanup if DB save fails (non-existent column on model)
        $badColumn = AttachmentColumn::make('nonexistent_json_col')->disk('private');
        /** @var AttachmentCell $badCell */
        $badCell = $badColumn->getComponent();
        $orphanPath = 'tabula/attachments/orders/bad/'.$order->id.'/01ORPHAN.pdf';

        try {
            $provider->store($order, $file, [
                'id' => '01ORPHAN',
                'name' => 'orphan.pdf',
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 20,
                'disk' => 'private',
                'directory' => 'tabula/attachments/orders/bad/'.$order->id,
                'visibility' => 'private',
                'storage_filename' => '01ORPHAN.pdf',
                'scan_status' => AttachmentScanStatus::Clean,
                'thumbnail_disk' => null,
                'thumbnail_path' => null,
                'uploaded_by' => null,
                'uploaded_at' => '2026-12-09T12:00:00Z',
                'meta' => [],
            ], $badColumn, $badCell, $request);
            $this->fail('Expected exception when saving to nonexistent column.');
        } catch (\Throwable) {
            Storage::disk('private')->assertMissing($orphanPath);
        }
    }

    public function test_relation_provider_lifecycle_eager_loading_and_collection_isolation(): void
    {
        $order = AttUnitOrder::create(['order_number' => 'ORD-REL']);

        $invoicesCol = AttachmentColumn::make('invoices')
            ->relation('documents', [], 'collection', 'invoices')
            ->disk('private');
        $receiptsCol = AttachmentColumn::make('receipts_rel')
            ->relation('documents', [], 'collection', 'receipts')
            ->disk('private');

        /** @var AttachmentCell $invoicesCell */
        $invoicesCell = $invoicesCol->getComponent();
        /** @var AttachmentCell $receiptsCell */
        $receiptsCell = $receiptsCol->getComponent();

        $this->assertSame(['documents'], $invoicesCell->getRelationEagerLoads($invoicesCol));

        $provider = new RelationAttachmentProvider;
        $request = Request::create('/orders');

        $pdf = UploadedFile::fake()->createWithContent('inv.pdf', '%PDF-1.4 test');
        $stored = $provider->store($order, $pdf, [
            'id' => '01REL1',
            'name' => 'inv.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 13,
            'disk' => 'private',
            'directory' => 'tabula/attachments/orders/invoices/'.$order->id,
            'visibility' => 'private',
            'storage_filename' => '01REL1.pdf',
            'scan_status' => AttachmentScanStatus::Clean,
            'thumbnail_disk' => null,
            'thumbnail_path' => null,
            'uploaded_by' => null,
            'uploaded_at' => '2026-12-09T12:00:00Z',
            'meta' => [],
        ], $invoicesCol, $invoicesCell, $request);

        Storage::disk('private')->assertExists($stored->path);

        // Eager loaded relation respects collection isolation
        $loadedOrder = AttUnitOrder::with($invoicesCell->getRelationEagerLoads($invoicesCol))->findOrFail($order->id);
        $this->assertTrue($loadedOrder->relationLoaded('documents'));
        $this->assertCount(1, $provider->list($loadedOrder, $invoicesCol, $invoicesCell, $request));
        $this->assertCount(0, $provider->list($loadedOrder, $receiptsCol, $receiptsCell, $request));
        $this->assertNull($provider->find($loadedOrder, $stored->id, $receiptsCol, $receiptsCell, $request));

        $this->assertTrue($provider->delete($loadedOrder, $stored, $invoicesCol, $invoicesCell, $request));
        Storage::disk('private')->assertMissing($stored->path);
        $this->assertSame([], $provider->list($order->fresh(), $invoicesCol, $invoicesCell, $request));
    }

    public function test_spatie_provider_fails_gracefully_without_package_and_works_with_has_media_double(): void
    {
        $column = AttachmentColumn::make('contracts')->spatieMediaLibrary('contracts', 'thumb')->disk('private');
        /** @var AttachmentCell $cell */
        $cell = $column->getComponent();
        $this->assertSame(['media'], $cell->getRelationEagerLoads($column));

        $provider = new SpatieMediaLibraryAttachmentProvider;
        $request = Request::create('/orders');
        $plainOrder = new AttUnitOrder(['order_number' => 'PLAIN']);

        try {
            $provider->list($plainOrder, $column, $cell, $request);
            $this->fail('Expected RuntimeException when model lacks HasMedia / Spatie package.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('spatie/laravel-medialibrary', $e->getMessage());
        }

        // Test double implementing Spatie HasMedia API
        $fakeModel = new class
        {
            /** @var array<string, list<object>> */
            public array $collections = [];

            /** @return list<object> */
            public function getMedia(string $collection = 'default'): array
            {
                return $this->collections[$collection] ?? [];
            }

            public function addMedia(UploadedFile $file): object
            {
                $owner = $this;

                return new class($owner, $file)
                {
                    private string $fileName = '';

                    private string $name = '';

                    /** @var array<string, mixed> */
                    private array $props = [];

                    public function __construct(
                        private readonly object $owner,
                        private readonly UploadedFile $file,
                    ) {}

                    public function usingFileName(string $name): self
                    {
                        $this->fileName = $name;

                        return $this;
                    }

                    public function usingName(string $name): self
                    {
                        $this->name = $name;

                        return $this;
                    }

                    /** @param array<string, mixed> $props */
                    public function withCustomProperties(array $props): self
                    {
                        $this->props = $props;

                        return $this;
                    }

                    public function toMediaCollection(string $collection, string $disk): object
                    {
                        $path = "spatie/{$collection}/{$this->fileName}";
                        Storage::disk($disk)->put($path, file_get_contents($this->file->getPathname()) ?: '');

                        $media = new class($this->owner, $collection, $disk, $path, $this->name, $this->fileName, $this->props)
                        {
                            public int $id = 99;

                            public string $uuid = 'spatie-uuid-99';

                            public string $mime_type = 'application/pdf';

                            public int $size = 11;

                            public string $created_at = '2026-12-09T12:00:00Z';

                            /** @param array<string, mixed> $props */
                            public function __construct(
                                private readonly object $owner,
                                private readonly string $collection,
                                public string $disk,
                                private readonly string $path,
                                public string $name,
                                public string $file_name,
                                private readonly array $props,
                            ) {}

                            public function getPathRelativeToRoot(string $conversion = ''): string
                            {
                                return $conversion === 'thumb' ? 'spatie/thumbs/thumb.png' : $this->path;
                            }

                            public function hasGeneratedConversion(string $conversion): bool
                            {
                                return $conversion === 'thumb';
                            }

                            public function getCustomProperty(string $key, mixed $default = null): mixed
                            {
                                return $this->props[$key] ?? $default;
                            }

                            public function delete(): bool
                            {
                                Storage::disk($this->disk)->delete($this->path);
                                $this->owner->collections[$this->collection] = array_values(array_filter(
                                    $this->owner->collections[$this->collection] ?? [],
                                    fn (object $item): bool => $item !== $this,
                                ));

                                return true;
                            }
                        };

                        $this->owner->collections[$collection][] = $media;

                        return $media;
                    }
                };
            }
        };

        $file = UploadedFile::fake()->createWithContent('msa.pdf', '%PDF-1.4 ok');
        $stored = $provider->store($fakeModel, $file, [
            'id' => '01SPATIE1',
            'name' => 'msa.pdf',
            'extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 11,
            'disk' => 'private',
            'directory' => 'ignored',
            'visibility' => 'private',
            'storage_filename' => '01SPATIE1.pdf',
            'scan_status' => AttachmentScanStatus::Clean,
            'thumbnail_disk' => null,
            'thumbnail_path' => null,
            'uploaded_by' => 'user:5',
            'uploaded_at' => '2026-12-09T12:00:00Z',
            'meta' => [],
        ], $column, $cell, $request);

        $this->assertSame('01SPATIE1', $stored->id);
        $this->assertSame('msa.pdf', $stored->name);
        $this->assertSame('spatie/thumbs/thumb.png', $stored->thumbnailPath);
        $this->assertCount(1, $provider->list($fakeModel, $column, $cell, $request));

        $stream = $provider->readStream($stored, $column, $cell);
        $this->assertIsResource($stream);
        $this->assertSame('%PDF-1.4 ok', stream_get_contents($stream));
        fclose($stream);

        $this->assertTrue($provider->delete($fakeModel, $stored, $column, $cell, $request));
        $this->assertSame([], $provider->list($fakeModel, $column, $cell, $request));
    }

    public function test_array_provider_and_custom_extension_resolution(): void
    {
        $fake = Tabula::fakeAttachments();
        $this->assertInstanceOf(ArrayAttachmentProvider::class, $fake);

        $column = Column::make('docs')->component(AttachmentCell::make()->arrayProvider());
        /** @var AttachmentCell $cell */
        $cell = $column->getComponent();
        $request = Request::create('/docs');
        $row = ['id' => 42];

        $seeded = new AttachmentRecord(
            id: '01ARR1',
            name: 'notes.txt',
            extension: 'txt',
            mimeType: 'text/plain',
            sizeBytes: 5,
            disk: 'array',
            path: 'memory/01ARR1.txt',
        );
        $fake->seed(42, 'docs', $seeded, 'hello');

        $manager = $this->app->make(AttachmentProviderManager::class);
        $resolved = $manager->resolve($cell);
        $this->assertSame($fake, $resolved);
        $this->assertCount(1, $resolved->list($row, $column, $cell, $request));

        // Custom extension registration & invalid return rejection
        $customProvider = new ArrayAttachmentProvider;
        Tabula::extendAttachmentProvider('custom_store', static fn (): AttachmentProvider => $customProvider);
        $this->assertSame($customProvider, $manager->driver('custom_store'));

        Tabula::extendAttachmentProvider('broken_store', static fn (): string => 'not-a-provider');
        $this->expectException(InvalidArgumentException::class);
        $manager->driver('broken_store');
    }

    public function test_json_column_provider_fails_loudly_and_cleans_up_orphans_when_row_missing_or_primary_key_unselected(): void
    {
        $provider = new JsonColumnAttachmentProvider;
        $column = AttachmentColumn::make('receipts')->disk('private');
        /** @var AttachmentCell $cell */
        $cell = $column->getComponent();
        $request = Request::create('/orders');

        // 1. Concurrent hard-delete before store() throws ModelNotFoundException and removes uploaded file + thumbnail
        $deletedOrder = AttUnitOrder::create(['order_number' => 'ORD-GONE']);
        $deletedOrderId = $deletedOrder->id;
        AttUnitOrder::whereKey($deletedOrderId)->forceDelete();

        $file = UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\nhello\n%%EOF");
        Storage::disk('private')->put('tabula/attachments/orders/receipts/'.$deletedOrderId.'/.thumbs/01GONE_thumb.png', 'thumb-bytes');

        try {
            $provider->store($deletedOrder, $file, [
                'id' => '01GONE',
                'name' => 'invoice.pdf',
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 20,
                'disk' => 'private',
                'directory' => 'tabula/attachments/orders/receipts/'.$deletedOrderId,
                'visibility' => 'private',
                'storage_filename' => '01GONE.pdf',
                'scan_status' => AttachmentScanStatus::Clean,
                'thumbnail_disk' => 'private',
                'thumbnail_path' => 'tabula/attachments/orders/receipts/'.$deletedOrderId.'/.thumbs/01GONE_thumb.png',
                'uploaded_by' => null,
                'uploaded_at' => '2026-12-09T12:00:00Z',
                'meta' => [],
            ], $column, $cell, $request);
            $this->fail('Expected ModelNotFoundException when target row no longer exists.');
        } catch (ModelNotFoundException) {
            Storage::disk('private')->assertMissing('tabula/attachments/orders/receipts/'.$deletedOrderId.'/01GONE.pdf');
            Storage::disk('private')->assertMissing('tabula/attachments/orders/receipts/'.$deletedOrderId.'/.thumbs/01GONE_thumb.png');
        }

        // 2. Concurrent soft-delete before store() also fails loudly and cleans up Storage
        $softOrder = AttUnitSoftDeleteOrder::create(['order_number' => 'ORD-SOFT']);
        $softId = $softOrder->id;
        AttUnitSoftDeleteOrder::whereKey($softId)->delete();

        try {
            $provider->store($softOrder, $file, [
                'id' => '01SOFT',
                'name' => 'invoice.pdf',
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 20,
                'disk' => 'private',
                'directory' => 'tabula/attachments/orders/receipts/'.$softId,
                'visibility' => 'private',
                'storage_filename' => '01SOFT.pdf',
                'scan_status' => AttachmentScanStatus::Clean,
                'thumbnail_disk' => null,
                'thumbnail_path' => null,
                'uploaded_by' => null,
                'uploaded_at' => '2026-12-09T12:00:00Z',
                'meta' => [],
            ], $column, $cell, $request);
            $this->fail('Expected ModelNotFoundException when target row was soft-deleted.');
        } catch (ModelNotFoundException) {
            Storage::disk('private')->assertMissing('tabula/attachments/orders/receipts/'.$softId.'/01SOFT.pdf');
        }

        // 3. Narrow select() omitting primary key rejects before writing to Storage
        $order = AttUnitOrder::create(['order_number' => 'ORD-NARROW']);
        $narrowOrder = AttUnitOrder::query()->select(['order_number', 'receipts'])->whereKey($order->id)->firstOrFail();

        try {
            $provider->store($narrowOrder, $file, [
                'id' => '01NARROW',
                'name' => 'invoice.pdf',
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 20,
                'disk' => 'private',
                'directory' => 'tabula/attachments/orders/receipts/'.$order->id,
                'visibility' => 'private',
                'storage_filename' => '01NARROW.pdf',
                'scan_status' => AttachmentScanStatus::Clean,
                'thumbnail_disk' => null,
                'thumbnail_path' => null,
                'uploaded_by' => null,
                'uploaded_at' => '2026-12-09T12:00:00Z',
                'meta' => [],
            ], $column, $cell, $request);
            $this->fail('Expected RuntimeException when row primary key is missing.');
        } catch (RuntimeException) {
            Storage::disk('private')->assertMissing('tabula/attachments/orders/receipts/'.$order->id.'/01NARROW.pdf');
        }
    }

    public function test_typed_and_untyped_row_and_item_auth_closures_handle_schema_row_and_item_levels(): void
    {
        $request = Request::create('/orders');
        $openOrder = new AttUnitOrder(['order_number' => 'OPEN']);
        $closedOrder = new AttUnitOrder(['order_number' => 'CLOSED']);

        $smallPdf = new AttachmentRecord(
            id: '01SMALL',
            name: 'small.pdf',
            extension: 'pdf',
            mimeType: 'application/pdf',
            sizeBytes: 100,
            disk: 'private',
            path: 'docs/small.pdf',
        );
        $lockedPdf = new AttachmentRecord(
            id: '01LOCKED',
            name: 'locked.pdf',
            extension: 'pdf',
            mimeType: 'application/pdf',
            sizeBytes: 5000,
            disk: 'private',
            path: 'docs/locked.pdf',
        );

        $cell = AttachmentCell::make()
            ->allowUpload(static fn (Request $req, AttUnitOrder $row): bool => $row->order_number === 'OPEN')
            ->allowDelete(static fn (Request $req, AttUnitOrder $row, AttachmentRecord $item): bool => $row->order_number === 'OPEN' && $item->name !== 'locked.pdf')
            ->allowDownload(static fn (AttUnitOrder $row, Request $req, AttachmentRecord $item): bool => $item->sizeBytes < 1000)
            ->allowPreview(static fn ($req, $row, $item): bool => $item->id !== '01LOCKED')
            ->authorizeView(static fn ($req, $row): bool => $row->order_number !== 'HIDDEN');

        // Schema level ($row = null, $record = null) must never throw TypeError or crash on untyped $row->...
        $this->assertTrue($cell->evaluateExplicitAuthorization('upload', $request, null, null));
        $this->assertTrue($cell->evaluateExplicitAuthorization('delete', $request, null, null));
        $this->assertTrue($cell->evaluateExplicitAuthorization('download', $request, null, null));
        $this->assertTrue($cell->evaluatesAllowPreview($request, null, null));
        $this->assertTrue($cell->evaluateExplicitAuthorization('view', $request, null, null));

        // Row level ($row != null, $record = null): row-only closures enforce per row; item closures return true
        $this->assertTrue($cell->evaluateExplicitAuthorization('upload', $request, $openOrder, null));
        $this->assertFalse($cell->evaluateExplicitAuthorization('upload', $request, $closedOrder, null));
        $this->assertTrue($cell->evaluateExplicitAuthorization('delete', $request, $openOrder, null));
        $this->assertTrue($cell->evaluateExplicitAuthorization('download', $request, $openOrder, null));
        $this->assertTrue($cell->evaluatesAllowPreview($request, $openOrder, null));

        // Nullable ?AttachmentRecord $item = null evaluates row guard at row level
        $nullableItemCell = AttachmentCell::make()
            ->allowDelete(static fn (Request $req, AttUnitOrder $row, ?AttachmentRecord $item = null): bool => $row->order_number === 'OPEN' && ($item === null || $item->name !== 'locked.pdf'));
        $this->assertTrue($nullableItemCell->evaluateExplicitAuthorization('delete', $request, null, null));
        $this->assertTrue($nullableItemCell->evaluateExplicitAuthorization('delete', $request, $openOrder, null));
        $this->assertFalse($nullableItemCell->evaluateExplicitAuthorization('delete', $request, $closedOrder, null));
        $this->assertFalse($nullableItemCell->evaluateExplicitAuthorization('delete', $request, $openOrder, $lockedPdf));
        $this->assertTrue($nullableItemCell->evaluateExplicitAuthorization('delete', $request, $openOrder, $smallPdf));

        // Item level ($row != null, $record != null)
        $this->assertTrue($cell->evaluateExplicitAuthorization('delete', $request, $openOrder, $smallPdf));
        $this->assertFalse($cell->evaluateExplicitAuthorization('delete', $request, $openOrder, $lockedPdf));
        $this->assertFalse($cell->evaluateExplicitAuthorization('delete', $request, $closedOrder, $smallPdf));
        $this->assertTrue($cell->evaluateExplicitAuthorization('download', $request, $openOrder, $smallPdf));
        $this->assertFalse($cell->evaluateExplicitAuthorization('download', $request, $openOrder, $lockedPdf));
        $this->assertTrue($cell->evaluatesAllowPreview($request, $openOrder, $smallPdf));
        $this->assertFalse($cell->evaluatesAllowPreview($request, $openOrder, $lockedPdf));

        // Single-param (Order $row) and (AttachmentRecord $item) and (Request $req, AttachmentRecord $item) variants
        $singleRowCell = AttachmentCell::make()
            ->allowUpload(static fn (AttUnitOrder $row): bool => $row->order_number === 'OPEN');
        $this->assertTrue($singleRowCell->evaluateExplicitAuthorization('upload', $request, null, null));
        $this->assertTrue($singleRowCell->evaluateExplicitAuthorization('upload', $request, $openOrder, null));
        $this->assertFalse($singleRowCell->evaluateExplicitAuthorization('upload', $request, $closedOrder, null));

        $singleItemCell = AttachmentCell::make()
            ->allowPreview(static fn (AttachmentRecord $item): bool => $item->name === 'small.pdf')
            ->allowDownload(static fn (Request $req, AttachmentRecord $item): bool => $item->sizeBytes < 1000);
        $this->assertTrue($singleItemCell->evaluatesAllowPreview($request, null, null));
        $this->assertTrue($singleItemCell->evaluatesAllowPreview($request, $openOrder, null));
        $this->assertTrue($singleItemCell->evaluatesAllowPreview($request, $openOrder, $smallPdf));
        $this->assertFalse($singleItemCell->evaluatesAllowPreview($request, $openOrder, $lockedPdf));
        $this->assertTrue($singleItemCell->evaluateExplicitAuthorization('download', $request, null, null));
        $this->assertTrue($singleItemCell->evaluateExplicitAuthorization('download', $request, $openOrder, null));
        $this->assertTrue($singleItemCell->evaluateExplicitAuthorization('download', $request, $openOrder, $smallPdf));
        $this->assertFalse($singleItemCell->evaluateExplicitAuthorization('download', $request, $openOrder, $lockedPdf));
    }

    public function test_json_column_provider_supports_collection_object_json_unicode_and_castable_json_casts(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));

        $order = AttUnitCastOrder::create(['order_number' => 'ORD-CASTS']);
        $provider = new JsonColumnAttachmentProvider;
        $request = Request::create('/orders');

        $castColumns = [
            'col_collection',
            'col_object',
            'col_unicode',
            'col_as_array_object',
            'col_as_collection',
            'col_enc_collection',
            'col_enc_object',
            'col_enc_array_object',
            'col_enc_as_collection',
        ];

        foreach ($castColumns as $attr) {
            $column = AttachmentColumn::make($attr)->jsonColumn($attr)->disk('private');
            /** @var AttachmentCell $cell */
            $cell = $column->getComponent();

            $ulid1 = strtolower((string) Str::ulid());
            $ulid2 = strtolower((string) Str::ulid());

            $first = $provider->store(
                $order,
                UploadedFile::fake()->createWithContent('résumé-日本語.pdf', '%PDF-1.4 first'),
                [
                    'id' => $ulid1,
                    'name' => 'résumé-日本語.pdf',
                    'extension' => 'pdf',
                    'mime_type' => 'application/pdf',
                    'size_bytes' => 14,
                    'disk' => 'private',
                    'directory' => "casts/{$attr}",
                    'visibility' => 'private',
                    'storage_filename' => "{$ulid1}.pdf",
                    'scan_status' => AttachmentScanStatus::Pending,
                    'thumbnail_disk' => null,
                    'thumbnail_path' => null,
                    'uploaded_by' => 'user:1',
                    'uploaded_at' => '2026-12-09T12:00:00Z',
                    'meta' => ['source' => 'portal', 'nested' => ['tag' => 'utf8-✓']],
                ],
                $column,
                $cell,
                $request,
            );

            $second = $provider->store(
                $order,
                UploadedFile::fake()->createWithContent('contract.pdf', '%PDF-1.4 second'),
                [
                    'id' => $ulid2,
                    'name' => 'contract.pdf',
                    'extension' => 'pdf',
                    'mime_type' => 'application/pdf',
                    'size_bytes' => 15,
                    'disk' => 'private',
                    'directory' => "casts/{$attr}",
                    'visibility' => 'private',
                    'storage_filename' => "{$ulid2}.pdf",
                    'scan_status' => AttachmentScanStatus::Clean,
                    'thumbnail_disk' => null,
                    'thumbnail_path' => null,
                    'uploaded_by' => 'user:1',
                    'uploaded_at' => '2026-12-09T12:01:00Z',
                    'meta' => [],
                ],
                $column,
                $cell,
                $request,
            );

            $fresh = $order->fresh();
            $this->assertNotNull($fresh);

            $listed = $provider->list($fresh, $column, $cell, $request);
            $this->assertCount(2, $listed, "Expected 2 stored records for cast [{$attr}].");
            $this->assertSame([$ulid1, $ulid2], [$listed[0]->id, $listed[1]->id]);
            $this->assertSame('résumé-日本語.pdf', $listed[0]->name);
            $this->assertSame(['source' => 'portal', 'nested' => ['tag' => 'utf8-✓']], $listed[0]->meta);

            $foundFirst = $provider->find($fresh, $ulid1, $column, $cell, $request);
            $this->assertNotNull($foundFirst);
            $this->assertSame(AttachmentScanStatus::Pending, $foundFirst->scanStatus);

            $this->assertTrue($provider->updateScanStatus($fresh, $ulid1, AttachmentScanStatus::Clean, $column, $cell));
            $afterScan = $provider->find($order->fresh(), $ulid1, $column, $cell, $request);
            $this->assertNotNull($afterScan);
            $this->assertSame(AttachmentScanStatus::Clean, $afterScan->scanStatus);

            $this->assertTrue($provider->delete($order, $first, $column, $cell, $request));
            Storage::disk('private')->assertMissing($first->path);

            $remaining = $provider->list($order->fresh(), $column, $cell, $request);
            $this->assertCount(1, $remaining);
            $this->assertSame($ulid2, $remaining[0]->id);

            $this->assertTrue($provider->delete($order, $second, $column, $cell, $request));
            $this->assertSame([], $provider->list($order->fresh(), $column, $cell, $request));
        }

        // Verify json:unicode stores unescaped UTF-8 in raw DB JSON (zero double-encoding)
        $unicodeCol = AttachmentColumn::make('col_unicode')->jsonColumn('col_unicode')->disk('private');
        /** @var AttachmentCell $unicodeCell */
        $unicodeCell = $unicodeCol->getComponent();
        $unicodeUlid = strtolower((string) Str::ulid());
        $provider->store(
            $order,
            UploadedFile::fake()->createWithContent('résumé-日本語.pdf', '%PDF-1.4 utf8'),
            [
                'id' => $unicodeUlid,
                'name' => 'résumé-日本語.pdf',
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 13,
                'disk' => 'private',
                'directory' => 'casts/raw-unicode',
                'visibility' => 'private',
                'storage_filename' => "{$unicodeUlid}.pdf",
                'scan_status' => AttachmentScanStatus::Clean,
                'thumbnail_disk' => null,
                'thumbnail_path' => null,
                'uploaded_by' => null,
                'uploaded_at' => '2026-12-09T12:00:00Z',
                'meta' => [],
            ],
            $unicodeCol,
            $unicodeCell,
            $request,
        );

        $rawDbJson = DB::table('att_unit_cast_orders')->where('id', $order->id)->value('col_unicode');
        $this->assertIsString($rawDbJson);
        $this->assertStringContainsString('résumé-日本語.pdf', $rawDbJson);
        $decodedRaw = json_decode($rawDbJson, true);
        $this->assertIsArray($decodedRaw);
        $this->assertSame($unicodeUlid, $decodedRaw[0]['id']);
    }

    public function test_relation_provider_supports_has_uuids_pk_custom_mapped_ulid_and_lookup_id_validation(): void
    {
        $order = AttUnitOrder::create(['order_number' => 'ORD-UUID-ULID']);
        $provider = new RelationAttachmentProvider;
        $request = Request::create('/orders');

        // 1. HasUuids primary key: store() skips 26-char ULID, lets HasUuids populate UUIDv7, list/find/delete work
        $uuidCol = AttachmentColumn::make('uuidDocuments')->relation('uuidDocuments')->disk('private');
        /** @var AttachmentCell $uuidCell */
        $uuidCell = $uuidCol->getComponent();

        $ulidSeed = strtolower((string) Str::ulid());
        $storedUuid = $provider->store(
            $order,
            UploadedFile::fake()->createWithContent('uuid-doc.pdf', '%PDF-1.4 uuid'),
            [
                'id' => $ulidSeed,
                'name' => 'uuid-doc.pdf',
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 13,
                'disk' => 'private',
                'directory' => "uuid/{$order->id}",
                'visibility' => 'private',
                'storage_filename' => "{$ulidSeed}.pdf",
                'scan_status' => AttachmentScanStatus::Clean,
                'thumbnail_disk' => null,
                'thumbnail_path' => null,
                'uploaded_by' => null,
                'uploaded_at' => '2026-12-09T12:00:00Z',
                'meta' => ['kind' => 'uuid'],
            ],
            $uuidCol,
            $uuidCell,
            $request,
        );

        $this->assertTrue(Str::isUuid($storedUuid->id));
        $this->assertNotSame($ulidSeed, $storedUuid->id);
        Storage::disk('private')->assertExists($storedUuid->path);

        $freshOrder = $order->fresh();
        $this->assertNotNull($freshOrder);
        $this->assertCount(1, $provider->list($freshOrder, $uuidCol, $uuidCell, $request));
        $foundUuid = $provider->find($order->fresh(), $storedUuid->id, $uuidCol, $uuidCell, $request);
        $this->assertNotNull($foundUuid);
        $this->assertSame($storedUuid->id, $foundUuid->id);

        // Invalid UUID lookup returns null without executing SQL (prevents PostgreSQL SQLSTATE[22P02])
        $freshForInvalidUuid = $order->fresh();
        $this->assertNotNull($freshForInvalidUuid);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertNull($provider->find($freshForInvalidUuid, 'not-a-uuid', $uuidCol, $uuidCell, $request));
        $this->assertNull($provider->find($freshForInvalidUuid, $ulidSeed, $uuidCol, $uuidCell, $request));
        $this->assertNull($provider->find($freshForInvalidUuid, '123', $uuidCol, $uuidCell, $request));
        $this->assertNull($provider->find($freshForInvalidUuid, '', $uuidCol, $uuidCell, $request));
        $uuidInvalidQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $uuidInvalidQueries, 'Invalid UUID lookups must return null before executing SQL.');

        $this->assertTrue($provider->delete($order->fresh(), $storedUuid, $uuidCol, $uuidCell, $request));
        Storage::disk('private')->assertMissing($storedUuid->path);
        $this->assertSame([], $provider->list($order->fresh(), $uuidCol, $uuidCell, $request));

        // 2. Auto-incrementing integer-PK model with custom mapped 'id' => 'ulid' writes ulid cleanly
        $ulidCol = AttachmentColumn::make('ulidDocuments')
            ->relation('ulidDocuments', ['id' => 'ulid'])
            ->disk('private');
        /** @var AttachmentCell $ulidCell */
        $ulidCell = $ulidCol->getComponent();

        $mappedUlid = strtolower((string) Str::ulid());
        $storedMapped = $provider->store(
            $order,
            UploadedFile::fake()->createWithContent('mapped-ulid.pdf', '%PDF-1.4 ulid'),
            [
                'id' => $mappedUlid,
                'name' => 'mapped-ulid.pdf',
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 13,
                'disk' => 'private',
                'directory' => "ulid/{$order->id}",
                'visibility' => 'private',
                'storage_filename' => "{$mappedUlid}.pdf",
                'scan_status' => AttachmentScanStatus::Clean,
                'thumbnail_disk' => null,
                'thumbnail_path' => null,
                'uploaded_by' => null,
                'uploaded_at' => '2026-12-09T12:00:00Z',
                'meta' => [],
            ],
            $ulidCol,
            $ulidCell,
            $request,
        );

        $this->assertSame($mappedUlid, $storedMapped->id);
        $dbUlidRow = AttUnitUlidDocument::query()->firstOrFail();
        $this->assertIsInt($dbUlidRow->id);
        $this->assertSame($mappedUlid, $dbUlidRow->ulid);

        $foundMapped = $provider->find($order->fresh(), $mappedUlid, $ulidCol, $ulidCell, $request);
        $this->assertNotNull($foundMapped);
        $this->assertSame($mappedUlid, $foundMapped->id);
        $this->assertTrue($provider->delete($order->fresh(), $storedMapped, $ulidCol, $ulidCell, $request));

        // 3. Incrementing integer-PK lookup rejects non-integer / zero / negative / overflow IDs with 0 SQL queries
        $intCol = AttachmentColumn::make('documents')->relation('documents')->disk('private');
        /** @var AttachmentCell $intCell */
        $intCell = $intCol->getComponent();

        $freshForInvalidInt = $order->fresh();
        $this->assertNotNull($freshForInvalidInt);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertNull($provider->find($freshForInvalidInt, 'not-an-int', $intCol, $intCell, $request));
        $this->assertNull($provider->find($freshForInvalidInt, '0', $intCol, $intCell, $request));
        $this->assertNull($provider->find($freshForInvalidInt, '-1', $intCol, $intCell, $request));
        $this->assertNull($provider->find($freshForInvalidInt, '01', $intCol, $intCell, $request));
        $this->assertNull($provider->find($freshForInvalidInt, '9223372036854775808', $intCol, $intCell, $request));
        $this->assertNull($provider->find($freshForInvalidInt, '99999999999999999999', $intCol, $intCell, $request));
        $intInvalidQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $intInvalidQueries, 'Invalid integer PK lookups must return null before executing SQL.');

        // Valid max signed 64-bit integer executes lookup cleanly without throwing
        $this->assertNull($provider->find($order->fresh(), '9223372036854775807', $intCol, $intCell, $request));

        // 4. HasUlids model preserves metadata ULID and rejects invalid ULIDs before executing SQL
        Schema::create('att_unit_has_ulid_documents', static function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('order_id');
            $table->string('original_name');
            $table->string('extension')->nullable();
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            $table->string('disk')->default('private');
            $table->string('storage_path');
            $table->string('scan_status')->default('clean');
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        $hasUlidCol = AttachmentColumn::make('hasUlidDocuments')->relation('hasUlidDocuments')->disk('private');
        /** @var AttachmentCell $hasUlidCell */
        $hasUlidCell = $hasUlidCol->getComponent();
        $expectedUlid = strtolower((string) Str::ulid());
        $storedHasUlid = $provider->store(
            $order,
            UploadedFile::fake()->createWithContent('has-ulid.pdf', '%PDF-1.4 ulidpk'),
            [
                'id' => $expectedUlid,
                'name' => 'has-ulid.pdf',
                'extension' => 'pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => 15,
                'disk' => 'private',
                'directory' => "has-ulid/{$order->id}",
                'visibility' => 'private',
                'storage_filename' => "{$expectedUlid}.pdf",
                'scan_status' => AttachmentScanStatus::Clean,
                'thumbnail_disk' => null,
                'thumbnail_path' => null,
                'uploaded_by' => null,
                'uploaded_at' => '2026-12-09T12:00:00Z',
                'meta' => [],
            ],
            $hasUlidCol,
            $hasUlidCell,
            $request,
        );
        $this->assertSame($expectedUlid, $storedHasUlid->id);
        $this->assertNotNull($provider->find($order->fresh(), $expectedUlid, $hasUlidCol, $hasUlidCell, $request));

        $freshForInvalidUlid = $order->fresh();
        $this->assertNotNull($freshForInvalidUlid);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertNull($provider->find($freshForInvalidUlid, 'not-a-ulid', $hasUlidCol, $hasUlidCell, $request));
        $ulidInvalidQueries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(0, $ulidInvalidQueries);
        $this->assertTrue($provider->delete($order->fresh(), $storedHasUlid, $hasUlidCol, $hasUlidCell, $request));
    }
}

final class AttUnitOrder extends Model
{
    protected $table = 'att_unit_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'receipts' => 'array',
        ];
    }

    /**
     * @return HasMany<AttUnitDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(AttUnitDocument::class, 'order_id');
    }

    /**
     * @return HasMany<AttUnitUuidDocument, $this>
     */
    public function uuidDocuments(): HasMany
    {
        return $this->hasMany(AttUnitUuidDocument::class, 'order_id');
    }

    /**
     * @return HasMany<AttUnitUlidDocument, $this>
     */
    public function ulidDocuments(): HasMany
    {
        return $this->hasMany(AttUnitUlidDocument::class, 'order_id');
    }

    /**
     * @return HasMany<AttUnitHasUlidDocument, $this>
     */
    public function hasUlidDocuments(): HasMany
    {
        return $this->hasMany(AttUnitHasUlidDocument::class, 'order_id');
    }
}

final class AttUnitHasUlidDocument extends Model
{
    use HasUlids;

    protected $table = 'att_unit_has_ulid_documents';

    protected $guarded = [];
}

final class AttUnitDocument extends Model
{
    protected $table = 'att_unit_documents';

    protected $guarded = [];
}

final class AttUnitUuidDocument extends Model
{
    use HasUuids;

    protected $table = 'att_unit_uuid_documents';

    protected $guarded = [];
}

final class AttUnitUlidDocument extends Model
{
    protected $table = 'att_unit_ulid_documents';

    protected $guarded = [];
}

final class AttUnitCastOrder extends Model
{
    protected $table = 'att_unit_cast_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'col_collection' => 'collection',
            'col_object' => 'object',
            'col_unicode' => 'json:unicode',
            'col_as_array_object' => AsArrayObject::nullable(),
            'col_as_collection' => AsCollection::class,
            'col_enc_collection' => 'encrypted:collection',
            'col_enc_object' => 'encrypted:object',
            'col_enc_array_object' => AsEncryptedArrayObject::class,
            'col_enc_as_collection' => AsEncryptedCollection::class,
        ];
    }
}

final class AttUnitSoftDeleteOrder extends Model
{
    use SoftDeletes;

    protected $table = 'att_unit_orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'receipts' => 'array',
        ];
    }
}
