<?php

declare(strict_types=1);

namespace Tabula\Support;

use Illuminate\Container\Container;
use InvalidArgumentException;
use Tabula\TabulaManager;

/**
 * Base driver manager providing container-safe config, TabulaManager resolution, and custom driver validation.
 *
 * @internal
 */
abstract class AbstractDriverManager
{
    public function __construct(
        protected readonly ?TabulaManager $tabula = null,
    ) {}

    protected function resolveTabulaManager(): TabulaManager
    {
        if ($this->tabula !== null) {
            return $this->tabula;
        }

        $container = Container::getInstance();

        return $container->bound(TabulaManager::class)
            ? $container->make(TabulaManager::class)
            : new TabulaManager($container);
    }

    /**
     * @return array<string, mixed>
     */
    protected function driverConfig(string $configPrefix, string $driverName): array
    {
        /** @var array<string, mixed> */
        return ContainerConfig::array("{$configPrefix}.{$driverName}");
    }

    protected function configString(string $key, string $default): string
    {
        return ContainerConfig::string($key, $default);
    }

    /**
     * @template TContract of object
     *
     * @param  array<string, callable>  $extensions
     * @param  class-string<TContract>  $contract
     * @return TContract|null
     */
    protected function resolveCustomExtension(
        array $extensions,
        string $driverName,
        string $contract,
        string $driverLabel,
        mixed ...$extraArgs,
    ): ?object {
        if (! isset($extensions[$driverName])) {
            return null;
        }

        $resolved = ($extensions[$driverName])(Container::getInstance(), ...$extraArgs);

        if (! $resolved instanceof $contract) {
            throw new InvalidArgumentException(sprintf(
                'Custom %s [%s] must implement %s.',
                $driverLabel,
                $driverName,
                $contract,
            ));
        }

        return $resolved;
    }
}
