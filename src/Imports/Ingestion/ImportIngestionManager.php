<?php

declare(strict_types=1);

namespace Tabula\Imports\Ingestion;

use Illuminate\Container\Container;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Console\TableDiscoverer;
use Tabula\Contracts\ImportIngestionSource;
use Tabula\Imports\ImportConfig;
use Tabula\Support\AbstractDriverManager;
use Tabula\Support\ContainerConfig;
use Throwable;

/**
 * Resolves built-in and custom ImportIngestionSource drivers and collects registered ingestion pipelines.
 */
final class ImportIngestionManager extends AbstractDriverManager
{
    public function driver(?string $name = null): ImportIngestionSource
    {
        $tabula = $this->resolveTabulaManager();
        $driverName = strtolower(trim($name ?? $this->configString('tabula.imports.ingestion.driver', 'null')));

        if ($driverName === '') {
            $driverName = 'null';
        }

        $driverConfig = $this->driverConfig('tabula.imports.ingestion.drivers', $driverName);

        $custom = $this->resolveCustomExtension(
            $tabula->importIngestionSourceExtensions(),
            $driverName,
            ImportIngestionSource::class,
            'import ingestion source',
            $driverConfig,
        );

        if ($custom !== null) {
            return $custom;
        }

        return match ($driverName) {
            'null' => new NullImportIngestionSource,
            'filesystem' => new FilesystemDiskIngestionSource,
            default => throw new InvalidArgumentException("Unsupported import ingestion source [{$driverName}]."),
        };
    }

    public function resolveForConfig(ImportIngestionConfig $config): ImportIngestionSource
    {
        $explicitDriver = $config->getDriver();

        if ($explicitDriver !== null && $explicitDriver !== '') {
            return $this->driver($explicitDriver);
        }

        $configuredDriver = strtolower(trim($this->configString('tabula.imports.ingestion.driver', 'null')));

        if ($configuredDriver !== '' && $configuredDriver !== 'null') {
            return $this->driver($configuredDriver);
        }

        $disk = $config->getDisk();

        if ($disk !== null && $disk !== '') {
            return $this->driver('filesystem');
        }

        return $this->driver('null');
    }

    /**
     * Collect all registered, configured, and table-declared automated ingestion pipelines.
     *
     * @return list<ImportIngestionPipeline>
     */
    public function collectPipelines(?TableDiscoverer $discoverer = null): array
    {
        $collected = [];
        $tabula = $this->resolveTabulaManager();
        $container = Container::getInstance();

        foreach ($tabula->registeredImportIngestions() as $pipeline) {
            $collected[$pipeline->getKey()] = $this->hydratePipelineConfigFromTableIfNeeded($pipeline, $container);
        }

        foreach (ContainerConfig::array('tabula.imports.ingestion.pipelines') as $entry) {
            if (is_callable($entry)) {
                $entry = $entry();
            }

            if ($entry instanceof ImportIngestionPipeline) {
                $collected[$entry->getKey()] = $this->hydratePipelineConfigFromTableIfNeeded($entry, $container);
            } elseif (is_array($entry)) {
                $resolved = ImportIngestionPipeline::fromArray($entry);
                $collected[$resolved->getKey()] = $this->hydratePipelineConfigFromTableIfNeeded($resolved, $container);
            }
        }

        $resolvedDiscoverer = $discoverer ?? ($container->bound(TableDiscoverer::class) ? $container->make(TableDiscoverer::class) : null);

        if ($resolvedDiscoverer instanceof TableDiscoverer) {
            foreach ($resolvedDiscoverer->discover() as $tableClass) {
                try {
                    /** @var AbstractTable<mixed> $table */
                    $table = $container->make($tableClass);
                    $importConfig = $table->import();

                    if (! $importConfig instanceof ImportConfig || ! $importConfig->hasAutomatedIngestion()) {
                        continue;
                    }

                    $ingestionConfig = $importConfig->getIngestionConfig();

                    if ($ingestionConfig === null) {
                        continue;
                    }

                    $key = $ingestionConfig->getPipelineKey() ?? $table->name();

                    if (isset($collected[$key])) {
                        continue;
                    }

                    $pipeline = ImportIngestionPipeline::make($key, $tableClass, $ingestionConfig);

                    try {
                        $prefix = $table->resolveConfig()->getRouteNamePrefix();
                        $pipeline->routeNamePrefix($prefix);
                    } catch (Throwable) {
                        // Keep default null route prefix when table config depends on active route context.
                    }

                    $collected[$key] = $pipeline;
                } catch (Throwable) {
                    // Skip tables requiring route/request dependencies outside HTTP context.
                }
            }
        }

        return array_values($collected);
    }

    private function hydratePipelineConfigFromTableIfNeeded(
        ImportIngestionPipeline $pipeline,
        Container $container,
    ): ImportIngestionPipeline {
        if ($pipeline->hasExplicitConfig()) {
            return $pipeline;
        }

        try {
            /** @var AbstractTable<mixed> $table */
            $table = $container->make($pipeline->getTableClass());
            $tableConfig = $table->import()?->getIngestionConfig();

            if ($tableConfig !== null) {
                $cloned = clone $tableConfig;
                $cloned->pipelineKey($pipeline->getKey());
                $pipeline->config($cloned);
            }
        } catch (Throwable) {
            // Leave fallback config when table requires route context.
        }

        return $pipeline;
    }
}
