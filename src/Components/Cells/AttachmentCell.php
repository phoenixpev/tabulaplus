<?php

declare(strict_types=1);

namespace Tabula\Components\Cells;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Tabula\AbstractTable;
use Tabula\Attachments\AttachmentConfig;
use Tabula\Attachments\AttachmentMimeSniffer;
use Tabula\Attachments\AttachmentProviderManager;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Columns\Column;
use Tabula\Components\CellComponent;
use Tabula\Contracts\AttachmentProvider;
use Tabula\Contracts\AttachmentScanner;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Throwable;
use Traversable;

/**
 * Opt-in document/attachment preview cell ("tabula:attachment") supporting multi-file drawer and drag-and-drop uploads.
 *
 * @template TRow of mixed = Model
 *
 * @extends CellComponent<TRow>
 */
class AttachmentCell extends CellComponent
{
    protected string|AttachmentProvider|null $provider = null;

    /** @var array<string, mixed> */
    protected array $providerOptions = [];

    protected string|Closure|null $disk = null;

    protected string|Closure|null $directory = null;

    protected ?string $visibility = null;

    protected ?bool $multiple = null;

    protected ?int $maxFiles = null;

    protected ?int $maxFileSizeKb = null;

    /** @var list<string>|null */
    protected ?array $acceptedMimes = null;

    protected ?string $acceptedLabel = null;

    protected ?int $maxImagePixels = null;

    protected ?int $maxZipEntries = null;

    protected ?int $maxZipUncompressedBytes = null;

    protected bool|Closure $allowUpload = false;

    protected bool $explicitAllowUpload = false;

    protected bool|Closure|null $authorizeUploadCallback = null;

    protected bool|Closure $allowDelete = false;

    protected bool $explicitAllowDelete = false;

    protected bool|Closure|null $authorizeDeleteCallback = null;

    protected bool|Closure $allowDownload = true;

    protected bool|Closure|null $authorizeDownloadCallback = null;

    protected bool|Closure $allowPreview = true;

    protected bool|Closure|null $authorizeViewCallback = null;

    protected bool $allowPublicEmbedPreview = false;

    protected ?int $signedUrlTtlSeconds = null;

    protected ?string $urlStrategy = null;

    protected string|AttachmentScanner|null $scanner = null;

    protected ?bool $blockUnscanned = null;

    protected bool $deleteQuarantinedOnUpload = true;

    protected ?bool $showThumbnails = null;

    protected int $maxInlineThumbnails = 3;

    protected ?string $emptyText = null;

    public function component(): string
    {
        return 'tabula:attachment';
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function provider(string|AttachmentProvider $provider, array $options = []): static
    {
        $this->provider = $provider;
        $this->providerOptions = $options;

        return $this;
    }

    public function jsonColumn(?string $attribute = null): static
    {
        $options = $attribute !== null && trim($attribute) !== '' ? ['attribute' => trim($attribute)] : [];

        return $this->provider('json_column', $options);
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
        $options = [
            'relation' => trim($relation),
            'column_map' => $columnMap,
        ];

        if ($collectionColumn !== null && trim($collectionColumn) !== '') {
            $options['collection_column'] = trim($collectionColumn);
        }

        if ($collectionValue !== null) {
            $options['collection_value'] = $collectionValue;
        }

        if ($storeUsing !== null) {
            $options['store_using'] = $storeUsing;
        }

        if ($deleteUsing !== null) {
            $options['delete_using'] = $deleteUsing;
        }

        return $this->provider('relation', $options);
    }

    public function spatieMediaLibrary(string $collection = 'default', ?string $thumbnailConversion = null): static
    {
        return $this->provider('spatie', [
            'collection' => trim($collection) !== '' ? trim($collection) : 'default',
            'thumbnail_conversion' => $thumbnailConversion !== null && trim($thumbnailConversion) !== ''
                ? trim($thumbnailConversion)
                : null,
        ]);
    }

    public function arrayProvider(): static
    {
        return $this->provider('array');
    }

    public function getProvider(): string|AttachmentProvider|null
    {
        return $this->provider;
    }

    /**
     * @return array<string, mixed>
     */
    public function getProviderOptions(): array
    {
        return $this->providerOptions;
    }

    public function disk(string|Closure|null $disk): static
    {
        $this->disk = $disk;

        return $this;
    }

    public function directory(string|Closure|null $directory): static
    {
        $this->directory = $directory;

        return $this;
    }

    public function visibility(string $visibility): static
    {
        $normalized = strtolower(trim($visibility));
        $this->visibility = in_array($normalized, ['private', 'public'], true) ? $normalized : 'private';

        return $this;
    }

    public function multiple(bool $multiple = true): static
    {
        $this->multiple = $multiple;

        if (! $multiple) {
            $this->maxFiles = 1;
        }

        return $this;
    }

    public function maxFiles(int $count): static
    {
        $this->maxFiles = max(1, $count);

        return $this;
    }

    public function maxFilesPerRow(int $count): static
    {
        return $this->maxFiles($count);
    }

    public function maxFileSizeKb(int $kilobytes): static
    {
        $this->maxFileSizeKb = max(1, $kilobytes);

        return $this;
    }

    /**
     * @param  list<string>  $mimes
     */
    public function acceptedMimes(array $mimes): static
    {
        $this->acceptedMimes = array_values(array_unique(array_filter(
            array_map(static fn (mixed $mime): string => strtolower(trim((string) $mime)), $mimes),
            static fn (string $mime): bool => $mime !== '',
        )));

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
        $this->acceptedLabel = $label !== null && trim($label) !== '' ? trim($label) : null;

        return $this;
    }

    public function maxImagePixels(int $pixels): static
    {
        $this->maxImagePixels = max(1, $pixels);

        return $this;
    }

    public function maxZipEntries(int $entries): static
    {
        $this->maxZipEntries = max(1, $entries);

        return $this;
    }

    public function maxZipUncompressedBytes(int $bytes): static
    {
        $this->maxZipUncompressedBytes = max(1024, $bytes);

        return $this;
    }

    public function maxArchiveUncompressedKb(int $kilobytes): static
    {
        return $this->maxZipUncompressedBytes(max(1, $kilobytes) * 1024);
    }

    public function allowUpload(bool|Closure $allow = true): static
    {
        $this->allowUpload = $allow;
        $this->explicitAllowUpload = true;

        if ($allow instanceof Closure) {
            $this->authorizeUploadCallback = $allow;
        }

        return $this;
    }

    public function authorizeUpload(bool|Closure $authorize): static
    {
        $this->authorizeUploadCallback = $authorize;

        if (! $this->explicitAllowUpload) {
            $this->allowUpload = $authorize !== false;
        }

        return $this;
    }

    public function allowDelete(bool|Closure $allow = true): static
    {
        $this->allowDelete = $allow;
        $this->explicitAllowDelete = true;

        if ($allow instanceof Closure) {
            $this->authorizeDeleteCallback = $allow;
        }

        return $this;
    }

    public function authorizeDelete(bool|Closure $authorize): static
    {
        $this->authorizeDeleteCallback = $authorize;

        if (! $this->explicitAllowDelete) {
            $this->allowDelete = $authorize !== false;
        }

        return $this;
    }

    public function allowDownload(bool|Closure $allow = true): static
    {
        $this->allowDownload = $allow;

        if ($allow instanceof Closure) {
            $this->authorizeDownloadCallback = $allow;
        }

        return $this;
    }

    public function authorizeDownload(bool|Closure $authorize): static
    {
        $this->authorizeDownloadCallback = $authorize;

        return $this;
    }

    public function allowPreview(bool|Closure $allow = true): static
    {
        $this->allowPreview = $allow;

        return $this;
    }

    public function authorizeView(bool|Closure $authorize): static
    {
        $this->authorizeViewCallback = $authorize;

        return $this;
    }

    public function evaluatesAllowPreview(Request $request, mixed $row = null, ?AttachmentRecord $record = null): bool
    {
        if (is_bool($this->allowPreview)) {
            return $this->allowPreview;
        }

        return $this->invokeAuthClosure($this->allowPreview, $request, $row, $record);
    }

    public function allowPublicEmbedPreview(bool $allow = true): static
    {
        $this->allowPublicEmbedPreview = $allow;

        return $this;
    }

    public function allowsPublicEmbedPreview(): bool
    {
        return $this->allowPublicEmbedPreview;
    }

    public function signedUrlTtlSeconds(int $seconds = 300): static
    {
        $this->signedUrlTtlSeconds = max(30, min(3600, $seconds));

        return $this;
    }

    public function urlStrategy(string $strategy = 'proxy'): static
    {
        $normalized = strtolower(trim($strategy));
        $this->urlStrategy = in_array($normalized, ['proxy', 'temporary_url'], true) ? $normalized : 'proxy';

        return $this;
    }

    public function getUrlStrategy(): string
    {
        return $this->urlStrategy ?? ContainerConfig::string('tabula.attachments.url_strategy', 'proxy');
    }

    public function scanner(string|AttachmentScanner|null $scanner): static
    {
        $this->scanner = $scanner;

        return $this;
    }

    public function blockUnscanned(bool $strict = true): static
    {
        $this->blockUnscanned = $strict;

        return $this;
    }

    public function strictScan(bool $strict = true): static
    {
        return $this->blockUnscanned($strict);
    }

    public function deleteQuarantinedOnUpload(bool $delete = true): static
    {
        $this->deleteQuarantinedOnUpload = $delete;

        return $this;
    }

    public function shouldDeleteQuarantinedOnUpload(): bool
    {
        return $this->deleteQuarantinedOnUpload;
    }

    public function showThumbnails(bool $show = true): static
    {
        $this->showThumbnails = $show;

        return $this;
    }

    public function maxInlineThumbnails(int $count = 3): static
    {
        $this->maxInlineThumbnails = max(1, min(10, $count));

        return $this;
    }

    public function maxVisibleBadges(int $count = 3): static
    {
        return $this->maxInlineThumbnails($count);
    }

    public function emptyText(?string $text): static
    {
        $this->emptyText = $text;

        return $this;
    }

    public function isUploadConfigured(?AttachmentConfig $tableConfig = null): bool
    {
        if ($tableConfig !== null && ! $tableConfig->isEnabled()) {
            return false;
        }

        if ($this->explicitAllowUpload) {
            return $this->allowUpload !== false && $this->authorizeUploadCallback !== false;
        }

        if ($this->authorizeUploadCallback !== null) {
            return $this->authorizeUploadCallback !== false;
        }

        return $tableConfig?->allowsUpload() ?? false;
    }

    public function isDeleteConfigured(?AttachmentConfig $tableConfig = null): bool
    {
        if ($tableConfig !== null && ! $tableConfig->isEnabled()) {
            return false;
        }

        if ($this->explicitAllowDelete) {
            return $this->allowDelete !== false && $this->authorizeDeleteCallback !== false;
        }

        if ($this->authorizeDeleteCallback !== null) {
            return $this->authorizeDeleteCallback !== false;
        }

        return $tableConfig?->allowsDelete() ?? false;
    }

    public function isDownloadConfigured(?AttachmentConfig $tableConfig = null): bool
    {
        if ($tableConfig !== null && ! $tableConfig->allowsDownload()) {
            return false;
        }

        if ($this->allowDownload === false || $this->authorizeDownloadCallback === false) {
            return false;
        }

        return true;
    }

    public function isPreviewConfigured(): bool
    {
        return $this->allowPreview !== false;
    }

    public function hasExplicitAuthorization(string $action): bool
    {
        return match ($action) {
            'view' => $this->authorizeViewCallback !== null,
            'download' => $this->authorizeDownloadCallback !== null,
            'upload' => $this->authorizeUploadCallback !== null,
            'delete' => $this->authorizeDeleteCallback !== null,
            default => false,
        };
    }

    public function evaluateExplicitAuthorization(
        string $action,
        Request $request,
        mixed $row = null,
        ?AttachmentRecord $record = null,
    ): bool {
        $callback = match ($action) {
            'view' => $this->authorizeViewCallback,
            'download' => $this->authorizeDownloadCallback,
            'upload' => $this->authorizeUploadCallback,
            'delete' => $this->authorizeDeleteCallback,
            default => null,
        };

        if ($callback === null) {
            return true;
        }

        if (is_bool($callback)) {
            return $callback;
        }

        return $this->invokeAuthClosure($callback, $request, $row, $record);
    }

    public function resolveProviderName(?AttachmentConfig $tableConfig = null): string|AttachmentProvider
    {
        return $this->provider
            ?? $tableConfig?->getProvider()
            ?? ContainerConfig::string('tabula.attachments.default_provider', 'json_column');
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveProviderOptions(?AttachmentConfig $tableConfig = null): array
    {
        if ($this->provider !== null) {
            return $this->providerOptions;
        }

        return $tableConfig?->getProviderOptions() ?? $this->providerOptions;
    }

    public function resolveDisk(mixed $row, Request $request, ?AttachmentConfig $tableConfig = null): string
    {
        if ($this->disk instanceof Closure) {
            $resolved = ($this->disk)($row, $request);

            if (is_string($resolved) && trim($resolved) !== '') {
                return trim($resolved);
            }
        } elseif (is_string($this->disk) && trim($this->disk) !== '') {
            return trim($this->disk);
        }

        return $tableConfig?->getDisk()
            ?? ContainerConfig::string('tabula.attachments.disk', 'local');
    }

    public function resolveDirectory(
        mixed $row,
        Request $request,
        ?AttachmentConfig $tableConfig = null,
        string $tableName = '',
        string $columnKey = '',
        string|int|null $rowId = null,
    ): string {
        $sniffer = new AttachmentMimeSniffer;

        if ($this->directory instanceof Closure) {
            $custom = ($this->directory)($row, $request);
            $dir = is_string($custom) ? trim($custom, '/') : '';

            return $dir !== '' ? $sniffer->assertSafeRelativePath($dir) : 'tabula/attachments';
        }

        $base = is_string($this->directory) && trim($this->directory) !== ''
            ? trim($this->directory, '/')
            : ($tableConfig?->getDirectory() ?? trim(ContainerConfig::string('tabula.attachments.directory', 'tabula/attachments'), '/'));

        $segments = array_filter([
            $base !== '' ? $base : null,
            $tableName !== '' ? $this->sanitizeDirectorySegment($tableName) : null,
            $columnKey !== '' ? $this->sanitizeDirectorySegment($columnKey) : null,
            $rowId !== null && (string) $rowId !== '' ? $this->sanitizeDirectorySegment((string) $rowId) : null,
        ], static fn (?string $segment): bool => $segment !== null && $segment !== '');

        return $sniffer->assertSafeRelativePath(implode('/', $segments));
    }

    public function resolveVisibility(?AttachmentConfig $tableConfig = null): string
    {
        return $this->visibility
            ?? $tableConfig?->getVisibility()
            ?? ContainerConfig::string('tabula.attachments.visibility', 'private');
    }

    public function resolveMaxFiles(?AttachmentConfig $tableConfig = null): int
    {
        if ($this->multiple === false) {
            return 1;
        }

        return $this->maxFiles
            ?? $tableConfig?->getMaxFilesPerRow()
            ?? ContainerConfig::int('tabula.attachments.max_files_per_row', 20, 1);
    }

    public function isMultiple(?AttachmentConfig $tableConfig = null): bool
    {
        if ($this->multiple === false) {
            return false;
        }

        return $this->resolveMaxFiles($tableConfig) > 1;
    }

    public function resolveMaxFileSizeKb(?AttachmentConfig $tableConfig = null): int
    {
        return $this->maxFileSizeKb
            ?? $tableConfig?->getMaxFileSizeKb()
            ?? ContainerConfig::int('tabula.attachments.max_file_size_kb', 10240, 1);
    }

    /**
     * @return list<string>
     */
    public function resolveAcceptedMimes(?AttachmentConfig $tableConfig = null): array
    {
        if ($this->acceptedMimes !== null) {
            return $this->acceptedMimes;
        }

        if ($tableConfig?->getAcceptedMimes() !== null) {
            return $tableConfig->getAcceptedMimes();
        }

        $configured = array_values(array_filter(
            array_map('strval', ContainerConfig::array('tabula.attachments.allowed_mimes', AttachmentMimeSniffer::defaultAllowedMimes())),
            static fn (string $mime): bool => trim($mime) !== '',
        ));

        return $configured !== [] ? $configured : AttachmentMimeSniffer::defaultAllowedMimes();
    }

    public function getAcceptedLabel(): ?string
    {
        return $this->acceptedLabel;
    }

    public function resolveMaxImagePixels(): int
    {
        return $this->maxImagePixels ?? ContainerConfig::int('tabula.attachments.max_image_pixels', 25000000, 1);
    }

    public function resolveMaxZipEntries(): int
    {
        return $this->maxZipEntries ?? ContainerConfig::int('tabula.attachments.max_zip_entries', 1000, 1);
    }

    public function resolveMaxZipUncompressedBytes(): int
    {
        return $this->maxZipUncompressedBytes ?? ContainerConfig::int('tabula.attachments.max_zip_uncompressed_bytes', 52428800, 1024);
    }

    public function getSignedUrlTtlSeconds(?AttachmentConfig $tableConfig = null): int
    {
        $ttl = $this->signedUrlTtlSeconds
            ?? $tableConfig?->getSignedUrlTtlSeconds()
            ?? ContainerConfig::int('tabula.attachments.signed_url_ttl_seconds', 300, 30);

        return max(30, min(3600, $ttl));
    }

    public function resolveSignedUrlTtlSeconds(?AttachmentConfig $tableConfig = null): int
    {
        return $this->getSignedUrlTtlSeconds($tableConfig);
    }

    public function resolveScanner(?AttachmentConfig $tableConfig = null): string|AttachmentScanner
    {
        return $this->scanner
            ?? $tableConfig?->getScanner()
            ?? ContainerConfig::string('tabula.attachments.scan.driver', 'null');
    }

    public function shouldBlockUnscanned(?AttachmentConfig $tableConfig = null): bool
    {
        return $this->blockUnscanned
            ?? $tableConfig?->isStrictScan()
            ?? ContainerConfig::bool('tabula.attachments.scan.strict', true);
    }

    public function resolveShowThumbnails(): bool
    {
        return $this->showThumbnails ?? ContainerConfig::bool('tabula.attachments.thumbnails.enabled', true);
    }

    public function getMaxInlineThumbnails(): int
    {
        return $this->maxInlineThumbnails;
    }

    public function getEmptyText(): ?string
    {
        return $this->emptyText;
    }

    /**
     * @param  Column<TRow>  $column
     * @return list<string>
     */
    public function getRelationEagerLoads(Column $column): array
    {
        $provider = $this->resolveProviderName();

        if ($provider instanceof AttachmentProvider) {
            return $provider->eagerLoadRelations($column, $this);
        }

        $normalized = strtolower(trim($provider));

        if ($normalized === 'relation') {
            $relation = $this->providerOptions['relation'] ?? null;

            return is_string($relation) && trim($relation) !== '' ? [trim($relation)] : [];
        }

        if (in_array($normalized, ['spatie', 'spatie_media'], true)) {
            return ['media'];
        }

        return [];
    }

    /**
     * Build schema props matching AttachmentCellSchemaProps in the frozen wire contract.
     *
     * @return array{
     *     multiple: bool,
     *     max_files: int,
     *     max_file_size_kb: int,
     *     accepted_mimes: list<string>,
     *     accepted_label: string|null,
     *     allow_upload: bool,
     *     allow_delete: bool,
     *     allow_download: bool,
     *     show_thumbnails: bool,
     *     max_inline_thumbnails: int,
     *     empty_text: string|null,
     * }
     */
    public function schemaProps(Request $request, ?AttachmentConfig $tableConfig = null): array
    {
        return [
            'multiple' => $this->isMultiple($tableConfig),
            'max_files' => $this->resolveMaxFiles($tableConfig),
            'max_file_size_kb' => $this->resolveMaxFileSizeKb($tableConfig),
            'accepted_mimes' => $this->resolveAcceptedMimes($tableConfig),
            'accepted_label' => $this->acceptedLabel,
            'allow_upload' => $this->isUploadConfigured($tableConfig),
            'allow_delete' => $this->isDeleteConfigured($tableConfig),
            'allow_download' => $this->isDownloadConfigured($tableConfig),
            'show_thumbnails' => $this->resolveShowThumbnails(),
            'max_inline_thumbnails' => $this->maxInlineThumbnails,
            'empty_text' => $this->emptyText,
        ];
    }

    /**
     * Evaluate row/column view authorization for exports and AI/dry-run serialization, failing closed when disabled or policy-gated without table context.
     *
     * @internal
     *
     * @param  TRow  $row
     * @param  AbstractTable<mixed>|null  $table
     */
    public function canViewForExport(
        Request $request,
        mixed $row = null,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): bool {
        if ($table !== null) {
            return PolicyResolver::authorizeAttachmentAction('view', $this, $table, $config ?? $table->resolveConfig(), $request, $row);
        }

        if ($config !== null && (($config->getAttachmentConfig() !== null && ! $config->getAttachmentConfig()->isEnabled()) || $config->usesPolicy())) {
            return false;
        }

        if ($this->hasExplicitAuthorization('view')) {
            return $this->evaluateExplicitAuthorization('view', $request, $row);
        }

        return true;
    }

    /**
     * Extract view-authorized AttachmentRecord instances for export formatters, or null when unauthorized or unavailable.
     *
     * @param  Column<TRow>  $column
     * @param  TRow  $row
     * @param  AbstractTable<mixed>|null  $table
     * @return list<AttachmentRecord>|null
     */
    public function extractAuthorizedExportRecords(
        Column $column,
        mixed $row,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): ?array {
        if ($row === null || ! $this->canViewForExport($request, $row, $table, $config)) {
            return null;
        }

        $effectiveConfig = $table !== null ? ($config ?? $table->resolveConfig()) : $config;

        try {
            $container = Container::getInstance();
            $providers = $container->bound(AttachmentProviderManager::class)
                ? $container->make(AttachmentProviderManager::class)
                : new AttachmentProviderManager;
            $records = $providers->resolve($this, $effectiveConfig?->getAttachmentConfig())->list($row, $column, $this, $request);
        } catch (Throwable) {
            return null;
        }

        $authorized = [];

        foreach ($records as $record) {
            if (! $record instanceof AttachmentRecord) {
                continue;
            }

            if ($table !== null && $effectiveConfig !== null) {
                if (! PolicyResolver::authorizeAttachmentAction('view', $this, $table, $effectiveConfig, $request, $row, $record)) {
                    continue;
                }
            } elseif ($this->hasExplicitAuthorization('view') && ! $this->evaluateExplicitAuthorization('view', $request, $row, $record)) {
                continue;
            }

            $authorized[] = $record;
        }

        return $authorized;
    }

    /**
     * Extract view-authorized safe basenames (zero paths or URLs) across any configured AttachmentProvider.
     *
     * @param  Column<TRow>  $column
     * @param  TRow  $row
     * @param  AbstractTable<mixed>|null  $table
     * @return list<string>
     */
    public function extractExportFilenames(
        Column $column,
        mixed $row,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        if ($row === null || ! $this->canViewForExport($request, $row, $table, $config)) {
            return [];
        }

        if ($table !== null || $this->hasExplicitAuthorization('view')) {
            $authorized = $this->extractAuthorizedExportRecords($column, $row, $request, $table, $config);

            return $authorized !== null ? $this->extractSafeNamesFromSource($authorized, $row) : [];
        }

        try {
            $container = Container::getInstance();
            $providers = $container->bound(AttachmentProviderManager::class)
                ? $container->make(AttachmentProviderManager::class)
                : new AttachmentProviderManager;
            $records = $providers->resolve($this, $config?->getAttachmentConfig())->list($row, $column, $this, $request);

            return $this->extractSafeNamesFromSource($records, $row);
        } catch (Throwable) {
            return $this->extractSafeNamesFromSource($column->extractValue($row), $row);
        }
    }

    /**
     * Format safe comma-separated view-authorized filenames across any configured AttachmentProvider (zero paths or URLs).
     *
     * @param  Column<TRow>  $column
     * @param  TRow  $row
     * @param  AbstractTable<mixed>|null  $table
     */
    public function formatColumnForExport(
        Column $column,
        mixed $row,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): string {
        return implode(', ', $this->extractExportFilenames($column, $row, $request, $table, $config));
    }

    /**
     * Return safe comma-separated filenames (zero server disk paths or URLs) for CSV/XLSX exports and clipboard.
     *
     * @param  TRow  $row
     */
    public function serializeValue(mixed $value, mixed $row): string
    {
        if ($this->hasExplicitAuthorization('view') && $this->authorizeViewCallback !== true) {
            return '';
        }

        return implode(', ', $this->extractSafeNamesFromSource($value, $row));
    }

    /**
     * @param  TRow  $row
     * @return list<string>
     */
    private function extractSafeNamesFromSource(mixed $source, mixed $row): array
    {
        if ($source === null && $row instanceof Model) {
            $provider = $this->resolveProviderName();

            if ($provider === 'relation') {
                $rel = $this->providerOptions['relation'] ?? null;

                if (is_string($rel) && $rel !== '' && $row->relationLoaded($rel)) {
                    $source = $row->getRelation($rel);
                }
            } elseif (in_array($provider, ['spatie', 'spatie_media'], true) && method_exists($row, 'getMedia')) {
                $collection = (string) ($this->providerOptions['collection'] ?? 'default');
                $source = $row->getMedia($collection);
            }
        }

        if (is_string($source) && $source !== '') {
            $decoded = json_decode($source, true);

            if (is_array($decoded)) {
                $source = $decoded;
            }
        }

        if ($source instanceof Model) {
            $source = [$source];
        } elseif ($source instanceof Traversable) {
            $source = iterator_to_array($source, false);
        }

        if (! is_array($source)) {
            return [];
        }

        $colMap = is_array($this->providerOptions['column_map'] ?? null) ? $this->providerOptions['column_map'] : [];
        $nameAttr = is_string($colMap['name'] ?? null) && $colMap['name'] !== '' ? $colMap['name'] : null;
        $collectionColumn = is_string($this->providerOptions['collection_column'] ?? null) && $this->providerOptions['collection_column'] !== ''
            ? $this->providerOptions['collection_column']
            : null;
        $collectionValue = $this->providerOptions['collection_value'] ?? null;

        $names = [];

        foreach ($source as $entry) {
            if ($collectionColumn !== null && $collectionValue !== null && ! $entry instanceof AttachmentRecord) {
                $actualCollection = is_array($entry)
                    ? ($entry[$collectionColumn] ?? null)
                    : (is_object($entry) ? data_get($entry, $collectionColumn) : null);

                if ($actualCollection !== null && (string) $actualCollection !== (string) $collectionValue) {
                    continue;
                }
            }

            if ($entry instanceof AttachmentRecord) {
                $rawName = $entry->name;
            } elseif (is_array($entry)) {
                $rawName = $entry['name'] ?? $entry['original_name'] ?? $entry['file_name'] ?? $entry['filename'] ?? null;
            } elseif (is_object($entry)) {
                $rawName = ($nameAttr !== null ? data_get($entry, $nameAttr) : null)
                    ?? data_get($entry, 'original_name')
                    ?? data_get($entry, 'name')
                    ?? data_get($entry, 'file_name')
                    ?? data_get($entry, 'filename');
            } else {
                $rawName = null;
            }

            if (! is_string($rawName) || trim($rawName) === '') {
                continue;
            }

            $safeName = basename(str_replace(['\\', "\0", "\r", "\n"], ['/', '', '', ''], trim($rawName)));

            if ($safeName !== '' && $safeName !== '.' && $safeName !== '..') {
                $names[] = $safeName;
            }
        }

        return $names;
    }

    private function sanitizeDirectorySegment(string $segment): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]/', '_', $segment) ?? '_';
        $clean = trim($clean, '.');

        return $clean !== '' ? $clean : 'item';
    }

    private function invokeAuthClosure(Closure $callback, Request $request, mixed $row, ?AttachmentRecord $record): bool
    {
        $ref = new ReflectionFunction($callback);
        $params = $ref->getParameters();

        if ($params === []) {
            return (bool) $callback();
        }

        if (count($params) === 1) {
            $firstParam = $params[0];

            if ($this->parameterAcceptsRecord($firstParam)) {
                if ($record === null) {
                    return $this->requiresNonNullRecord($firstParam) ? true : (bool) $callback(null);
                }

                return (bool) $callback($record);
            }

            if (! $firstParam->hasType() || $this->parameterAcceptsRequest($firstParam, $request)) {
                return (bool) $callback($request);
            }

            // Row-scoped single-param closure (e.g. fn (Order $row)): stay enabled at schema level and enforce per row.
            if ($row === null) {
                return true;
            }

            return (bool) $callback($row);
        }

        $slots = [];
        $assignedRequest = false;
        $assignedRow = false;
        $assignedRecord = false;

        foreach ($params as $index => $param) {
            if (! $assignedRequest && $this->parameterAcceptsRequest($param, $request)) {
                $slots[$index] = 'request';
                $assignedRequest = true;

                continue;
            }

            if (! $assignedRecord && $this->parameterAcceptsRecord($param)) {
                $slots[$index] = 'record';
                $assignedRecord = true;

                continue;
            }

            if ($index === 0 && $param->hasType()) {
                $slots[$index] = 'row';
                $assignedRow = true;

                continue;
            }

            $slots[$index] = null;
        }

        foreach ($params as $index => $param) {
            if ($slots[$index] !== null) {
                continue;
            }

            if ($index === 0 && ! $assignedRequest && ! $param->hasType()) {
                $slots[$index] = 'request';
                $assignedRequest = true;

                continue;
            }

            if (! $assignedRow) {
                $slots[$index] = 'row';
                $assignedRow = true;

                continue;
            }

            if (! $assignedRequest) {
                $slots[$index] = 'request';
                $assignedRequest = true;

                continue;
            }

            if (! $assignedRecord) {
                $slots[$index] = 'record';
                $assignedRecord = true;
            }
        }

        $args = [];

        foreach ($params as $index => $param) {
            $slot = $slots[$index];

            if ($slot === 'row') {
                if ($row === null) {
                    return true;
                }

                $args[] = $row;
            } elseif ($slot === 'record') {
                if ($record === null && $this->requiresNonNullRecord($param)) {
                    return true;
                }

                $args[] = $record;
            } elseif ($slot === 'request') {
                $args[] = $request;
            }
        }

        return (bool) $callback(...$args);
    }

    private function parameterAcceptsRequest(ReflectionParameter $param, Request $request): bool
    {
        return $this->typeContainsClass(
            $param->getType(),
            static fn (string $name): bool => $name === Request::class
                || is_a($request, $name)
                || is_a($name, Request::class, true),
        );
    }

    private function parameterAcceptsRecord(ReflectionParameter $param): bool
    {
        return $this->typeContainsClass(
            $param->getType(),
            static fn (string $name): bool => $name === AttachmentRecord::class
                || is_a(AttachmentRecord::class, $name, true),
        );
    }

    private function requiresNonNullRecord(ReflectionParameter $param): bool
    {
        if (! $param->allowsNull()) {
            return true;
        }

        return ! $param->hasType() && ! $param->isOptional();
    }

    /**
     * @param  callable(string): bool  $matcher
     */
    private function typeContainsClass(?ReflectionType $type, callable $matcher): bool
    {
        if ($type instanceof ReflectionNamedType) {
            return ! $type->isBuiltin() && $matcher($type->getName());
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($this->typeContainsClass($member, $matcher)) {
                    return true;
                }
            }
        }

        return false;
    }
}
