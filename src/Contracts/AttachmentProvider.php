<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Columns\Column;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Enums\AttachmentScanStatus;

/**
 * Swappable persistence and file-streaming contract for AttachmentCell columns.
 */
interface AttachmentProvider
{
    /**
     * List all attachments for the given row and column.
     *
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     * @return list<AttachmentRecord>
     */
    public function list(mixed $row, Column $column, AttachmentCell $cell, Request $request): array;

    /**
     * Find a single attachment scoped strictly to the given row and column.
     *
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     */
    public function find(mixed $row, string $attachmentId, Column $column, AttachmentCell $cell, Request $request): ?AttachmentRecord;

    /**
     * Persist a validated upload and return its normalized AttachmentRecord.
     *
     * @param  array{
     *     id: string,
     *     name: string,
     *     extension: string|null,
     *     mime_type: string,
     *     size_bytes: int,
     *     disk: string,
     *     directory: string,
     *     visibility: string,
     *     storage_filename: string,
     *     scan_status: AttachmentScanStatus,
     *     thumbnail_disk: string|null,
     *     thumbnail_path: string|null,
     *     uploaded_by: string|null,
     *     uploaded_at: string,
     *     meta: array<string, mixed>,
     * }  $metadata
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     */
    public function store(mixed $row, UploadedFile $file, array $metadata, Column $column, AttachmentCell $cell, Request $request): AttachmentRecord;

    /**
     * Delete an attachment record and its underlying stored file(s).
     *
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     */
    public function delete(mixed $row, AttachmentRecord $record, Column $column, AttachmentCell $cell, Request $request): bool;

    /**
     * Open a readable stream for the attachment (or its thumbnail when $thumbnail is true).
     *
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     * @return resource|null
     */
    public function readStream(AttachmentRecord $record, Column $column, AttachmentCell $cell, bool $thumbnail = false): mixed;

    /**
     * Eloquent relation paths to eager-load during table queries to avoid N+1 queries.
     *
     * @param  Column<mixed>  $column
     * @param  AttachmentCell<mixed>  $cell
     * @return list<string>
     */
    public function eagerLoadRelations(Column $column, AttachmentCell $cell): array;
}
