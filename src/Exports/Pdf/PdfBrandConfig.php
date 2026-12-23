<?php

declare(strict_types=1);

namespace Tabula\Exports\Pdf;

use InvalidArgumentException;
use Tabula\Support\ContainerConfig;

/**
 * Branded styling, layout, and safety configuration for PDF report exports.
 */
final class PdfBrandConfig
{
    /** @var list<string> */
    public const PAPERS = ['a4', 'letter', 'legal'];

    /** @var list<string> */
    public const ORIENTATIONS = ['auto', 'portrait', 'landscape'];

    public const DEFAULT_MAX_LOGO_BYTES = 524_288;

    private string $paper = 'a4';

    private string $orientation = 'auto';

    private bool $allowOrientationSelection = false;

    private int $maxRows = 5000;

    private ?string $title = null;

    private ?string $subtitle = null;

    private ?string $brandName = null;

    private string $brandColor = '#1e293b';

    private string $accentColor = '#3b82f6';

    private ?string $logoPath = null;

    /** @var list<string>|null */
    private ?array $allowedLogoDirectories = null;

    private int $maxLogoBytes = self::DEFAULT_MAX_LOGO_BYTES;

    private ?string $footerText = null;

    private bool $includeActiveFilters = true;

    private bool $includeSummaries = true;

    private bool $repeatHeaders = true;

    private bool $pageNumbers = true;

    private ?string $watermark = null;

    private ?string $renderer = null;

    private ?string $emptyMessage = null;

    /** @var array<string, string> */
    private array $metadata = [];

    public static function make(): self
    {
        return new self;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config = []): self
    {
        $source = $config !== [] ? $config : ContainerConfig::array('tabula.exports.drivers.pdf');
        $hardMaxRows = max(1, (int) ($source['hard_max_rows'] ?? 25000));
        $instance = new self;

        if (isset($source['paper']) && is_string($source['paper']) && $source['paper'] !== '') {
            $instance->paper($source['paper']);
        }

        if (isset($source['orientation']) && is_string($source['orientation']) && $source['orientation'] !== '') {
            $instance->orientation($source['orientation']);
        }

        if (array_key_exists('allow_orientation_selection', $source)) {
            $instance->allowOrientationSelection((bool) $source['allow_orientation_selection']);
        }

        if (isset($source['max_rows']) && is_numeric($source['max_rows'])) {
            $instance->maxRows(min((int) $source['max_rows'], $hardMaxRows));
        }

        if (isset($source['title']) && is_string($source['title']) && $source['title'] !== '') {
            $instance->title($source['title']);
        }

        if (isset($source['subtitle']) && is_string($source['subtitle']) && $source['subtitle'] !== '') {
            $instance->subtitle($source['subtitle']);
        }

        if (isset($source['brand_name']) && is_string($source['brand_name']) && $source['brand_name'] !== '') {
            $instance->brandName($source['brand_name']);
        }

        if (isset($source['brand_color']) && is_string($source['brand_color']) && $source['brand_color'] !== '') {
            $instance->brandColor($source['brand_color']);
        }

        if (isset($source['accent_color']) && is_string($source['accent_color']) && $source['accent_color'] !== '') {
            $instance->accentColor($source['accent_color']);
        }

        if (isset($source['logo_path']) && is_string($source['logo_path']) && $source['logo_path'] !== '') {
            $instance->logoPath($source['logo_path']);
        }

        if (isset($source['allowed_logo_directories']) && is_array($source['allowed_logo_directories'])) {
            $dirs = [];

            foreach ($source['allowed_logo_directories'] as $dir) {
                if (is_string($dir) && trim($dir) !== '') {
                    $dirs[] = trim($dir);
                }
            }

            $instance->allowedLogoDirectories($dirs);
        }

        if (isset($source['max_logo_bytes']) && is_numeric($source['max_logo_bytes'])) {
            $instance->maxLogoBytes((int) $source['max_logo_bytes']);
        }

        if (isset($source['footer_text']) && is_string($source['footer_text']) && $source['footer_text'] !== '') {
            $instance->footerText($source['footer_text']);
        }

        if (array_key_exists('include_active_filters', $source)) {
            $instance->includeActiveFilters((bool) $source['include_active_filters']);
        }

        if (array_key_exists('include_summaries', $source)) {
            $instance->includeSummaries((bool) $source['include_summaries']);
        }

        if (array_key_exists('repeat_headers', $source)) {
            $instance->repeatHeaders((bool) $source['repeat_headers']);
        }

        if (array_key_exists('page_numbers', $source)) {
            $instance->pageNumbers((bool) $source['page_numbers']);
        }

        if (isset($source['watermark']) && is_string($source['watermark']) && $source['watermark'] !== '') {
            $instance->watermark($source['watermark']);
        }

        if (isset($source['renderer']) && is_string($source['renderer']) && $source['renderer'] !== '') {
            $instance->renderer($source['renderer']);
        }

        if (isset($source['empty_message']) && is_string($source['empty_message']) && $source['empty_message'] !== '') {
            $instance->emptyMessage($source['empty_message']);
        }

        return $instance;
    }

    public function paper(string $paper): self
    {
        $normalized = strtolower(trim($paper));

        if (! in_array($normalized, self::PAPERS, true)) {
            throw new InvalidArgumentException("Invalid PDF paper size [{$paper}]. Expected a4, letter, or legal.");
        }

        $this->paper = $normalized;

        return $this;
    }

    public function orientation(string $orientation): self
    {
        $normalized = strtolower(trim($orientation));

        if (! in_array($normalized, self::ORIENTATIONS, true)) {
            throw new InvalidArgumentException("Invalid PDF orientation [{$orientation}]. Expected auto, portrait, or landscape.");
        }

        $this->orientation = $normalized;

        return $this;
    }

    public function allowOrientationSelection(bool $allow = true): self
    {
        $this->allowOrientationSelection = $allow;

        return $this;
    }

    public function maxRows(int $maxRows): self
    {
        if ($maxRows < 1) {
            throw new InvalidArgumentException('PDF maxRows() must be at least 1.');
        }

        $this->maxRows = $maxRows;

        return $this;
    }

    public function title(?string $title): self
    {
        $this->title = $this->normalizeNullableText($title);

        return $this;
    }

    public function subtitle(?string $subtitle): self
    {
        $this->subtitle = $this->normalizeNullableText($subtitle);

        return $this;
    }

    public function brandName(?string $brandName): self
    {
        $this->brandName = $this->normalizeNullableText($brandName);

        return $this;
    }

    public function brandColor(string $hexColor): self
    {
        $this->brandColor = self::validateHexColor($hexColor, 'brand_color');

        return $this;
    }

    public function accentColor(string $hexColor): self
    {
        $this->accentColor = self::validateHexColor($hexColor, 'accent_color');

        return $this;
    }

    public function logoPath(?string $logoPath): self
    {
        $this->logoPath = $this->normalizeNullableText($logoPath);

        return $this;
    }

    /**
     * @param  list<string>|null  $directories
     */
    public function allowedLogoDirectories(?array $directories): self
    {
        $this->allowedLogoDirectories = $directories;

        return $this;
    }

    public function maxLogoBytes(int $bytes): self
    {
        if ($bytes < 1 || $bytes > 5_242_880) {
            throw new InvalidArgumentException('PDF maxLogoBytes() must be between 1 and 5242880 bytes.');
        }

        $this->maxLogoBytes = $bytes;

        return $this;
    }

    public function footerText(?string $footerText): self
    {
        $this->footerText = $this->normalizeNullableText($footerText);

        return $this;
    }

    public function includeActiveFilters(bool $include = true): self
    {
        $this->includeActiveFilters = $include;

        return $this;
    }

    public function includeSummaries(bool $include = true): self
    {
        $this->includeSummaries = $include;

        return $this;
    }

    public function repeatHeaders(bool $repeat = true): self
    {
        $this->repeatHeaders = $repeat;

        return $this;
    }

    public function pageNumbers(bool $show = true): self
    {
        $this->pageNumbers = $show;

        return $this;
    }

    public function watermark(?string $watermark): self
    {
        $this->watermark = $this->normalizeNullableText($watermark);

        return $this;
    }

    public function renderer(?string $renderer): self
    {
        $this->renderer = $this->normalizeNullableText($renderer);

        return $this;
    }

    public function emptyMessage(?string $message): self
    {
        $this->emptyMessage = $this->normalizeNullableText($message);

        return $this;
    }

    /**
     * @param  array<string, string>  $metadata
     */
    public function metadata(array $metadata): self
    {
        $clean = [];

        foreach ($metadata as $key => $value) {
            $clean[(string) $key] = $value;
        }

        $this->metadata = $clean;

        return $this;
    }

    public function withOverrides(
        ?string $paper = null,
        ?string $orientation = null,
        ?string $watermark = null,
    ): self {
        $clone = clone $this;

        if ($paper !== null && $paper !== '') {
            $clone->paper($paper);
        }

        if ($orientation !== null && $orientation !== '') {
            $clone->orientation($orientation);
        }

        if ($watermark !== null && $watermark !== '') {
            $clone->watermark($watermark);
        }

        return $clone;
    }

    public function resolveEffectiveOrientation(int $columnCount): string
    {
        if ($this->orientation === 'landscape') {
            return 'landscape';
        }

        if ($this->orientation === 'portrait') {
            return 'portrait';
        }

        return $columnCount >= 7 ? 'landscape' : 'portrait';
    }

    public function getPaper(): string
    {
        return $this->paper;
    }

    public function getOrientation(): string
    {
        return $this->orientation;
    }

    public function allowsOrientationSelection(): bool
    {
        return $this->allowOrientationSelection;
    }

    public function getMaxRows(): int
    {
        return $this->maxRows;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getSubtitle(): ?string
    {
        return $this->subtitle;
    }

    public function getBrandName(): ?string
    {
        return $this->brandName;
    }

    public function getBrandColor(): string
    {
        return $this->brandColor;
    }

    public function getAccentColor(): string
    {
        return $this->accentColor;
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    public function brandRgb(): array
    {
        return self::hexToRgb($this->brandColor);
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    public function accentRgb(): array
    {
        return self::hexToRgb($this->accentColor);
    }

    public function getLogoPath(): ?string
    {
        return $this->logoPath;
    }

    /**
     * @return list<string>|null
     */
    public function getAllowedLogoDirectories(): ?array
    {
        return $this->allowedLogoDirectories;
    }

    public function getMaxLogoBytes(): int
    {
        return $this->maxLogoBytes;
    }

    public function getFooterText(): ?string
    {
        return $this->footerText;
    }

    public function includesActiveFilters(): bool
    {
        return $this->includeActiveFilters;
    }

    public function includesSummaries(): bool
    {
        return $this->includeSummaries;
    }

    public function repeatsHeaders(): bool
    {
        return $this->repeatHeaders;
    }

    public function showsPageNumbers(): bool
    {
        return $this->pageNumbers;
    }

    public function getWatermark(): ?string
    {
        return $this->watermark;
    }

    public function getRenderer(): ?string
    {
        return $this->renderer;
    }

    public function getEmptyMessage(): ?string
    {
        return $this->emptyMessage;
    }

    /**
     * @return array<string, string>
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * @return array{
     *     default_paper: string,
     *     default_orientation: string,
     *     allow_orientation_selection: bool,
     *     max_rows: int,
     * }
     */
    public function toSchema(): array
    {
        return [
            'default_paper' => $this->paper,
            'default_orientation' => $this->orientation,
            'allow_orientation_selection' => $this->allowOrientationSelection,
            'max_rows' => $this->maxRows,
        ];
    }

    public static function validateHexColor(string $hexColor, string $field = 'color'): string
    {
        $normalized = strtolower(trim($hexColor));

        if (preg_match('/^#[0-9a-f]{6}$/', $normalized) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Invalid PDF %s [%s]. Expected a 6-digit hex color like #1e293b.', $field, $hexColor),
            );
        }

        return $normalized;
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    private static function hexToRgb(string $hex): array
    {
        $r = hexdec(substr($hex, 1, 2)) / 255.0;
        $g = hexdec(substr($hex, 3, 2)) / 255.0;
        $b = hexdec(substr($hex, 5, 2)) / 255.0;

        return [$r, $g, $b];
    }

    private function normalizeNullableText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
