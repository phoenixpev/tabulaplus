<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Closure;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Contracts\AttachmentProvider;
use Tabula\Contracts\AttachmentScanner;
use Tabula\Enums\Alignment;
use Tabula\Enums\WrapMode;

/**
 * Attachment column shorthand pre-wired with AttachmentCell, non-sortable/non-searchable defaults, and fluent forwarding.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 *
 * @extends Column<TRow>
 */
class AttachmentColumn extends Column
{
    protected function setUp(): void
    {
        $this->component = AttachmentCell::make();
        $this->sortable = false;
        $this->searchable = false;
        $this->align = Alignment::Left;
        $this->wrap = WrapMode::Nowrap;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function provider(string|AttachmentProvider $provider, array $options = []): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->provider($provider, $options);
        }

        return $this;
    }

    public function jsonColumn(?string $attribute = null): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->jsonColumn($attribute);
        }

        return $this;
    }

    /**
     * @param  array<string, string>  $columnMap
     */
    public function relation(
        string $relation,
        array $columnMap = [],
        ?string $collectionColumn = null,
        ?string $collectionValue = null,
        ?Closure $storeUsing = null,
        ?Closure $deleteUsing = null,
    ): static {
        if ($this->component instanceof AttachmentCell) {
            $this->component->relation($relation, $columnMap, $collectionColumn, $collectionValue, $storeUsing, $deleteUsing);
        }

        return $this;
    }

    public function spatieMediaLibrary(string $collection = 'default', ?string $thumbnailConversion = null): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->spatieMediaLibrary($collection, $thumbnailConversion);
        }

        return $this;
    }

    public function arrayProvider(): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->arrayProvider();
        }

        return $this;
    }

    public function disk(string|Closure|null $disk): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->disk($disk);
        }

        return $this;
    }

    public function directory(string|Closure|null $directory): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->directory($directory);
        }

        return $this;
    }

    public function visibility(string $visibility): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->visibility($visibility);
        }

        return $this;
    }

    public function multiple(bool $multiple = true): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->multiple($multiple);
        }

        return $this;
    }

    public function maxFiles(int $count): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->maxFiles($count);
        }

        return $this;
    }

    public function maxFilesPerRow(int $count): static
    {
        return $this->maxFiles($count);
    }

    public function maxFileSizeKb(int $kilobytes): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->maxFileSizeKb($kilobytes);
        }

        return $this;
    }

    /**
     * @param  list<string>  $mimes
     */
    public function acceptedMimes(array $mimes): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->acceptedMimes($mimes);
        }

        return $this;
    }

    /**
     * @param  list<string>  $mimes
     */
    public function acceptedMimeTypes(array $mimes): static
    {
        return $this->acceptedMimes($mimes);
    }

    public function acceptedLabel(?string $label): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->acceptedLabel($label);
        }

        return $this;
    }

    public function maxImagePixels(int $pixels): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->maxImagePixels($pixels);
        }

        return $this;
    }

    public function maxZipEntries(int $entries): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->maxZipEntries($entries);
        }

        return $this;
    }

    public function maxZipUncompressedBytes(int $bytes): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->maxZipUncompressedBytes($bytes);
        }

        return $this;
    }

    public function maxArchiveUncompressedKb(int $kilobytes): static
    {
        return $this->maxZipUncompressedBytes(max(1, $kilobytes) * 1024);
    }

    public function allowUpload(bool|Closure $allow = true): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->allowUpload($allow);
        }

        return $this;
    }

    public function authorizeUpload(bool|Closure $authorize): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->authorizeUpload($authorize);
        }

        return $this;
    }

    public function allowDelete(bool|Closure $allow = true): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->allowDelete($allow);
        }

        return $this;
    }

    public function authorizeDelete(bool|Closure $authorize): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->authorizeDelete($authorize);
        }

        return $this;
    }

    public function allowDownload(bool|Closure $allow = true): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->allowDownload($allow);
        }

        return $this;
    }

    public function authorizeDownload(bool|Closure $authorize): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->authorizeDownload($authorize);
        }

        return $this;
    }

    public function allowPreview(bool|Closure $allow = true): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->allowPreview($allow);
        }

        return $this;
    }

    public function authorizeView(bool|Closure $authorize): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->authorizeView($authorize);
        }

        return $this;
    }

    public function allowPublicEmbedPreview(bool $allow = true): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->allowPublicEmbedPreview($allow);
        }

        return $this;
    }

    public function signedUrlTtlSeconds(int $seconds = 300): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->signedUrlTtlSeconds($seconds);
        }

        return $this;
    }

    public function urlStrategy(string $strategy = 'proxy'): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->urlStrategy($strategy);
        }

        return $this;
    }

    public function scanner(string|AttachmentScanner|null $scanner): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->scanner($scanner);
        }

        return $this;
    }

    public function blockUnscanned(bool $strict = true): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->blockUnscanned($strict);
        }

        return $this;
    }

    public function strictScan(bool $strict = true): static
    {
        return $this->blockUnscanned($strict);
    }

    public function deleteQuarantinedOnUpload(bool $delete = true): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->deleteQuarantinedOnUpload($delete);
        }

        return $this;
    }

    public function showThumbnails(bool $show = true): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->showThumbnails($show);
        }

        return $this;
    }

    public function maxInlineThumbnails(int $count = 3): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->maxInlineThumbnails($count);
        }

        return $this;
    }

    public function maxVisibleBadges(int $count = 3): static
    {
        return $this->maxInlineThumbnails($count);
    }

    public function emptyText(?string $text): static
    {
        if ($this->component instanceof AttachmentCell) {
            $this->component->emptyText($text);
        }

        return $this;
    }
}
