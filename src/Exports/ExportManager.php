<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use Tabula\Contracts\ExportDriver;
use Tabula\Exports\Drivers\CsvExportDriver;
use Tabula\Exports\Drivers\OpenSpoutXlsxDriver;
use Tabula\TabulaManager;

/**
 * Resolves built-in and custom ExportDriver instances with config and per-export options.
 */
final class ExportManager
{
    public function __construct(
        private readonly ?TabulaManager $tabula = null,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function driver(?string $format = null, array $options = []): ExportDriver
    {
        $repo = $this->resolveConfig();
        $formatName = strtolower($format ?? $this->configString($repo, 'tabula.exports.default_format', 'csv'));
        $driverConfig = $this->driverConfig($repo, $formatName);
        $globalSanitize = $repo === null ? true : ($repo->get('tabula.exports.sanitize_formulas', true) === true);

        $extensions = $this->resolveTabulaManager()->exportDriverExtensions();

        if (isset($extensions[$formatName])) {
            $resolved = ($extensions[$formatName])(Container::getInstance(), $driverConfig);

            if (! $resolved instanceof ExportDriver) {
                throw new InvalidArgumentException(sprintf(
                    'Custom export driver [%s] must implement %s.',
                    $formatName,
                    ExportDriver::class,
                ));
            }

            return $this->applyOptions($resolved, $driverConfig, $globalSanitize, $options);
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

    /**
     * @return array<string, mixed>
     */
    private function driverConfig(?ConfigRepository $repo, string $format): array
    {
        $cfg = $repo?->get("tabula.exports.drivers.{$format}", []);

        return is_array($cfg) ? $cfg : [];
    }

    private function configString(?ConfigRepository $repo, string $key, string $default): string
    {
        $val = $repo?->get($key, $default);

        return is_string($val) && $val !== '' ? $val : $default;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return null;
        }

        $repo = $container->make('config');

        return $repo instanceof ConfigRepository ? $repo : null;
    }

    private function resolveTabulaManager(): TabulaManager
    {
        if ($this->tabula !== null) {
            return $this->tabula;
        }

        $container = Container::getInstance();

        return $container->bound(TabulaManager::class)
            ? $container->make(TabulaManager::class)
            : new TabulaManager($container);
    }
}
