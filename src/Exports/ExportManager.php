<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Illuminate\Container\Container;
use InvalidArgumentException;
use Tabula\Contracts\ExportDriver;
use Tabula\Exports\Drivers\CsvExportDriver;
use Tabula\Exports\Drivers\OpenSpoutXlsxDriver;
use Tabula\Exports\Drivers\PdfExportDriver;
use Tabula\Exports\Pdf\PdfBrandConfig;
use Tabula\Exports\Pdf\PdfRendererManager;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;

/**
 * Resolves built-in and custom ExportDriver instances with config and per-export options.
 */
final class ExportManager extends AbstractDriverManager
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function driver(?string $format = null, array $options = []): ExportDriver
    {
        $formatName = strtolower($format ?? $this->configString('tabula.exports.default_format', 'csv'));
        $driverConfig = $this->driverConfig('tabula.exports.drivers', $formatName);
        $globalSanitize = ContainerConfig::bool('tabula.exports.sanitize_formulas', true);

        $custom = $this->resolveCustomExtension(
            $this->resolveTabulaManager()->exportDriverExtensions(),
            $formatName,
            ExportDriver::class,
            'export driver',
            $driverConfig,
        );

        if ($custom !== null) {
            return $this->applyOptions($custom, $driverConfig, $globalSanitize, $options);
        }

        $driverClass = is_string($driverConfig['driver'] ?? null) ? $driverConfig['driver'] : null;

        if ($driverClass === null || $driverClass === '') {
            $driverClass = match ($formatName) {
                'csv' => CsvExportDriver::class,
                'xlsx' => OpenSpoutXlsxDriver::class,
                default => throw new InvalidArgumentException("Unsupported export format [{$formatName}]."),
            };
        }

        if ($driverClass === CsvExportDriver::class) {
            $driver = new CsvExportDriver(
                delimiter: is_string($driverConfig['delimiter'] ?? null) ? $driverConfig['delimiter'] : ',',
                enclosure: is_string($driverConfig['enclosure'] ?? null) ? $driverConfig['enclosure'] : '"',
                includeBom: array_key_exists('include_bom', $driverConfig) ? (bool) $driverConfig['include_bom'] : true,
                sanitizeFormulas: $globalSanitize,
            );
        } elseif ($driverClass === OpenSpoutXlsxDriver::class) {
            $driver = new OpenSpoutXlsxDriver(
                sheetName: is_string($driverConfig['sheet_name'] ?? null) ? $driverConfig['sheet_name'] : 'Export',
                sanitizeFormulas: $globalSanitize,
            );
        } elseif ($driverClass === PdfExportDriver::class) {
            $container = Container::getInstance();
            $rendererManager = $container->bound(PdfRendererManager::class)
                ? $container->make(PdfRendererManager::class)
                : null;
            $brandConfig = (array_key_exists('pdf_brand', $options) && $options['pdf_brand'] instanceof PdfBrandConfig)
                ? null
                : PdfBrandConfig::fromConfig($driverConfig);

            $driver = new PdfExportDriver(
                rendererManager: $rendererManager instanceof PdfRendererManager ? $rendererManager : null,
                rendererName: is_string($driverConfig['renderer'] ?? null) ? $driverConfig['renderer'] : null,
                brandConfig: $brandConfig,
            );
        } else {
            $driver = Container::getInstance()->make($driverClass);

            if (! $driver instanceof ExportDriver) {
                throw new InvalidArgumentException(sprintf(
                    'Configured export driver [%s] must implement %s.',
                    $driverClass,
                    ExportDriver::class,
                ));
            }
        }

        return $this->applyOptions($driver, $driverConfig, $globalSanitize, $options);
    }

    /**
     * @param  array<string, mixed>  $driverConfig
     * @param  array<string, mixed>  $options
     */
    private function applyOptions(
        ExportDriver $driver,
        array $driverConfig,
        bool $globalSanitize,
        array $options,
    ): ExportDriver {
        if ($driver instanceof PdfExportDriver) {
            $pdfOptions = [];

            foreach ([
                'pdf_brand',
                'pdf_paper',
                'pdf_orientation',
                'metadata_header',
                'watermark',
                'active_filters',
                'summaries',
                'max_rows',
                'pdf_renderer',
                'renderer',
                'gotenberg',
                'chroot',
                'title',
                'subtitle',
                'generated_at',
                'empty_message',
            ] as $key) {
                if (array_key_exists($key, $options)) {
                    $pdfOptions[$key] = $options[$key];
                } elseif (in_array($key, ['renderer', 'gotenberg', 'chroot'], true) && array_key_exists($key, $driverConfig)) {
                    $pdfOptions[$key] = $driverConfig[$key];
                }
            }

            return $driver->withOptions($pdfOptions);
        }

        if (! method_exists($driver, 'withOptions')) {
            return $driver;
        }

        $merged = array_merge(
            $driverConfig,
            ['sanitize_formulas' => $globalSanitize],
            $options,
        );

        $configured = $driver->withOptions($merged);

        return $configured instanceof ExportDriver ? $configured : $driver;
    }
}
