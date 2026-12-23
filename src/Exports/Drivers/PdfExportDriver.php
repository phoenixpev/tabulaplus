<?php

declare(strict_types=1);

namespace Tabula\Exports\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use OverflowException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tabula\Contracts\ExportDriver;
use Tabula\Contracts\PdfRenderer;
use Tabula\Exports\ExportRunner;
use Tabula\Exports\Pdf\PdfBrandConfig;
use Tabula\Exports\Pdf\PdfDocument;
use Tabula\Exports\Pdf\PdfRendererManager;
use Tabula\Support\ContainerConfig;

/**
 * Branded PDF report export driver delegating rendering to PdfRendererManager (pure_php, dompdf, gotenberg, or custom).
 */
final class PdfExportDriver implements ExportDriver
{
    /** @var list<list<scalar|null>> */
    private array $metadataHeader = [];

    private ?string $watermark = null;

    private ?string $paperOverride = null;

    private ?string $orientationOverride = null;

    /** @var list<array{label: string, value: string}> */
    private array $activeFilters = [];

    /** @var list<array{label: string, value: string}> */
    private array $summaries = [];

    private ?int $maxRows = null;

    private ?string $title = null;

    private ?string $subtitle = null;

    private ?string $generatedAt = null;

    private ?string $emptyMessage = null;

    private ?string $explicitRendererOverride = null;

    /** @var array<string, mixed> */
    private array $rendererOptions = [];

    public function __construct(
        private ?PdfRendererManager $rendererManager = null,
        private ?string $rendererName = null,
        private ?PdfBrandConfig $brandConfig = null,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function withOptions(array $options): static
    {
        $clone = clone $this;

        if (array_key_exists('pdf_brand', $options)) {
            if ($options['pdf_brand'] instanceof PdfBrandConfig) {
                $clone->brandConfig = clone $options['pdf_brand'];
            } elseif (is_array($options['pdf_brand'])) {
                $clone->brandConfig = PdfBrandConfig::fromConfig($options['pdf_brand']);
            } elseif ($options['pdf_brand'] === null) {
                $clone->brandConfig = null;
            }
        }

        if (isset($options['pdf_renderer']) && is_string($options['pdf_renderer']) && trim($options['pdf_renderer']) !== '') {
            $clone->explicitRendererOverride = strtolower(trim($options['pdf_renderer']));
        } elseif (isset($options['renderer']) && is_string($options['renderer']) && trim($options['renderer']) !== '') {
            $clone->rendererName = strtolower(trim($options['renderer']));
        }

        if (isset($options['gotenberg']) && is_array($options['gotenberg'])) {
            $clone->rendererOptions['gotenberg'] = $options['gotenberg'];
        }

        if (isset($options['chroot']) && is_string($options['chroot']) && trim($options['chroot']) !== '') {
            $clone->rendererOptions['chroot'] = trim($options['chroot']);
        }

        if (isset($options['metadata_header']) && is_array($options['metadata_header'])) {
            $rows = [];

            foreach ($options['metadata_header'] as $row) {
                if (is_array($row)) {
                    $rows[] = array_values($row);
                }
            }

            $clone->metadataHeader = $rows;
        }

        if (array_key_exists('watermark', $options)) {
            $clone->watermark = is_string($options['watermark']) && trim($options['watermark']) !== ''
                ? trim($options['watermark'])
                : null;
        }

        if (array_key_exists('pdf_paper', $options)) {
            $clone->paperOverride = is_string($options['pdf_paper']) && trim($options['pdf_paper']) !== ''
                ? trim($options['pdf_paper'])
                : null;
        }

        if (array_key_exists('pdf_orientation', $options)) {
            $clone->orientationOverride = is_string($options['pdf_orientation']) && trim($options['pdf_orientation']) !== ''
                ? trim($options['pdf_orientation'])
                : null;
        }

        if (isset($options['active_filters']) && is_array($options['active_filters'])) {
            $clone->activeFilters = $this->normalizeLabelValuePairs($options['active_filters']);
        }

        if (isset($options['summaries']) && is_array($options['summaries'])) {
            $clone->summaries = $this->normalizeLabelValuePairs($options['summaries']);
        }

        if (array_key_exists('max_rows', $options) && is_numeric($options['max_rows'])) {
            $hardMax = ContainerConfig::int('tabula.exports.drivers.pdf.hard_max_rows', 25000, min: 1);
            $clone->maxRows = max(1, min((int) $options['max_rows'], $hardMax));
        }

        if (array_key_exists('title', $options)) {
            $clone->title = is_string($options['title']) && trim($options['title']) !== ''
                ? trim($options['title'])
                : null;
        }

        if (array_key_exists('subtitle', $options)) {
            $clone->subtitle = is_string($options['subtitle']) && trim($options['subtitle']) !== ''
                ? trim($options['subtitle'])
                : null;
        }

        if (array_key_exists('generated_at', $options)) {
            $clone->generatedAt = is_string($options['generated_at']) && trim($options['generated_at']) !== ''
                ? trim($options['generated_at'])
                : null;
        }

        if (array_key_exists('empty_message', $options)) {
            $clone->emptyMessage = is_string($options['empty_message']) && trim($options['empty_message']) !== ''
                ? trim($options['empty_message'])
                : null;
        }

        return $clone;
    }

    public function format(): string
    {
        return 'pdf';
    }

    public function extension(): string
    {
        return 'pdf';
    }

    public function mimeType(): string
    {
        return 'application/pdf';
    }

    public function stream(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        $downloadName = ExportRunner::normalizeFilename($filename, $this->extension());
        $defaultTitle = pathinfo($downloadName, PATHINFO_FILENAME);
        $brand = $this->resolveEffectiveBrandConfig();
        $document = $this->buildDocument($defaultTitle !== '' ? $defaultTitle : 'Export', $headers, $rows, $brand);
        $pdfBytes = $this->resolveRenderer()->renderToString($document);

        return new StreamedResponse(static function () use ($pdfBytes): void {
            echo $pdfBytes;
        }, 200, [
            'Content-Type' => $this->mimeType(),
            'Content-Disposition' => "attachment; filename=\"{$downloadName}\"",
            'Content-Length' => (string) strlen($pdfBytes),
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function writeToFile(string $localPath, array $headers, iterable $rows): void
    {
        $defaultTitle = pathinfo($localPath, PATHINFO_FILENAME);
        $brand = $this->resolveEffectiveBrandConfig();
        $document = $this->buildDocument($defaultTitle !== '' ? $defaultTitle : 'Export', $headers, $rows, $brand);

        $this->resolveRenderer()->renderToFile($localPath, $document);
    }

    private function resolveEffectiveBrandConfig(): PdfBrandConfig
    {
        $base = $this->brandConfig !== null
            ? clone $this->brandConfig
            : PdfBrandConfig::fromConfig();

        return $base->withOverrides(
            paper: $this->paperOverride,
            orientation: $this->orientationOverride,
            watermark: $this->watermark,
        );
    }

    private function resolveRenderer(): PdfRenderer
    {
        // Preserve explicit table PdfBrandConfig::renderer() over config defaults while letting explicit pdf_renderer win.
        $name = $this->explicitRendererOverride
            ?? ($this->brandConfig !== null ? $this->brandConfig->getRenderer() : null)
            ?? $this->rendererName;

        return $this->resolveRendererManager()->driver($name, $this->rendererOptions);
    }

    private function resolveRendererManager(): PdfRendererManager
    {
        if ($this->rendererManager !== null) {
            return $this->rendererManager;
        }

        $container = Container::getInstance();

        if ($container->bound(PdfRendererManager::class)) {
            $manager = $container->make(PdfRendererManager::class);

            if ($manager instanceof PdfRendererManager) {
                return $manager;
            }
        }

        return new PdfRendererManager;
    }

    /**
     * @param  list<string>  $headers
     * @param  iterable<list<scalar|null>>  $rows
     */
    private function buildDocument(
        string $defaultTitle,
        array $headers,
        iterable $rows,
        PdfBrandConfig $brand,
    ): PdfDocument {
        $hardMax = ContainerConfig::int('tabula.exports.drivers.pdf.hard_max_rows', 25000, min: 1);
        $effectiveMaxRows = min($this->maxRows ?? $brand->getMaxRows(), $brand->getMaxRows(), $hardMax);
        $boundedRows = $this->collectBoundedRows($rows, $effectiveMaxRows);

        return new PdfDocument(
            title: $this->title ?? $defaultTitle,
            headers: array_values($headers),
            rows: $boundedRows,
            brand: $brand,
            activeFilters: $this->activeFilters,
            summaries: $this->summaries,
            watermark: $this->watermark,
            generatedAt: $this->generatedAt ?? CarbonImmutable::now('UTC')->format('Y-m-d H:i').' UTC',
            metadata: $this->buildMetadataMap(),
            subtitle: $this->subtitle,
            emptyMessage: $this->emptyMessage,
        );
    }

    /**
     * @param  iterable<list<scalar|null>>  $rows
     * @return list<list<scalar|null>>
     */
    private function collectBoundedRows(iterable $rows, int $maxRows): array
    {
        $collected = [];
        $count = 0;

        foreach ($rows as $row) {
            $count++;

            if ($count > $maxRows) {
                throw new OverflowException(
                    sprintf('PDF export rows exceed maximum allowed for PDF (%d).', $maxRows),
                );
            }

            $collected[] = array_values($row);
        }

        return $collected;
    }

    /**
     * @return array<string, string>
     */
    private function buildMetadataMap(): array
    {
        $metadata = [];
        $noteCounter = 1;

        foreach ($this->metadataHeader as $row) {
            $parts = [];

            foreach ($row as $cell) {
                if ($cell === null) {
                    continue;
                }

                $text = is_bool($cell)
                    ? ($cell ? 'true' : 'false')
                    : trim((string) $cell);

                if ($text !== '') {
                    $parts[] = $text;
                }
            }

            if ($parts === []) {
                continue;
            }

            if (count($parts) === 1) {
                $label = $noteCounter === 1 ? 'Note' : "Note {$noteCounter}";
                $noteCounter++;
                $metadata[$label] = $parts[0];

                continue;
            }

            $label = array_shift($parts);
            $value = implode(' — ', $parts);

            if (array_key_exists($label, $metadata)) {
                $metadata[$label] .= '; '.$value;
            } else {
                $metadata[$label] = $value;
            }
        }

        return $metadata;
    }

    /**
     * @param  array<array-key, mixed>  $items
     * @return list<array{label: string, value: string}>
     */
    private function normalizeLabelValuePairs(array $items): array
    {
        $normalized = [];

        foreach ($items as $key => $item) {
            if (is_array($item) && array_key_exists('label', $item) && array_key_exists('value', $item)) {
                $label = $this->stringifyValue($item['label']);
                $value = $this->stringifyValue($item['value']);

                if ($label !== '' && $value !== '') {
                    $normalized[] = ['label' => $label, 'value' => $value];
                }

                continue;
            }

            if (is_string($key) && trim($key) !== '') {
                $value = $this->stringifyValue($item);

                if ($value !== '') {
                    $normalized[] = ['label' => trim($key), 'value' => $value];
                }
            }
        }

        return $normalized;
    }

    private function stringifyValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return trim((string) $value);
        }

        if (is_array($value)) {
            $parts = [];

            foreach ($value as $entry) {
                $str = $this->stringifyValue($entry);

                if ($str !== '') {
                    $parts[] = $str;
                }
            }

            return implode(', ', $parts);
        }

        return '';
    }
}
