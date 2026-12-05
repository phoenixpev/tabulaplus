<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Filesystem\Filesystem;
use ReflectionClass;
use Tabula\AbstractTable;
use Tabula\Routing\TableRouteRegistry;

/**
 * Discovers concrete AbstractTable subclasses from configured directories and mounted Route::table() entries.
 */
final class TableDiscoverer
{
    public function __construct(
        private readonly Filesystem $files,
        private readonly ?TableRouteRegistry $registry = null,
    ) {}

    /**
     * @param  list<string>|null  $paths
     * @return list<class-string<AbstractTable>>
     */
    public function discover(?array $paths = null, bool $includeMountedRoutes = true): array
    {
        $scanPaths = $paths !== null && $paths !== []
            ? $paths
            : $this->resolveConfiguredPaths();

        $classes = [];

        foreach ($scanPaths as $directory) {
            if (! is_string($directory) || $directory === '' || ! $this->files->isDirectory($directory)) {
                continue;
            }

            foreach ($this->files->allFiles($directory) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $fqcn = $this->extractClassFromFile($file->getRealPath() ?: $file->getPathname());

                if ($fqcn === null) {
                    continue;
                }

                if (! class_exists($fqcn)) {
                    require_once $file->getRealPath() ?: $file->getPathname();
                }

                if ($this->isConcreteTableClass($fqcn)) {
                    $classes[$fqcn] = true;
                }
            }
        }

        if ($includeMountedRoutes && ($paths === null || $paths === [])) {
            $registry = $this->resolveRegistry();

            if ($registry !== null) {
                foreach ($registry->allTableClasses() as $tableClass) {
                    if ($this->isConcreteTableClass($tableClass)) {
                        $classes[$tableClass] = true;
                    }
                }
            }
        }

        $result = array_keys($classes);
        sort($result);

        return $result;
    }

    /**
     * @param  list<string>|null  $paths
     * @return class-string<AbstractTable>|null
     */
    public function resolveClass(string $nameOrFqcn, ?array $paths = null): ?string
    {
        $normalized = ltrim(str_replace('/', '\\', trim($nameOrFqcn)), '\\');

        if ($normalized === '') {
            return null;
        }

        $candidates = [
            $normalized,
            'App\\Tables\\'.$normalized,
        ];

        foreach ($candidates as $candidate) {
            if ($this->isConcreteTableClass($candidate)) {
                /** @var class-string<AbstractTable> $candidate */
                return $candidate;
            }
        }

        $shortTarget = class_basename($normalized);

        foreach ($this->discover($paths) as $discovered) {
            if ($discovered === $normalized || strcasecmp(class_basename($discovered), $shortTarget) === 0) {
                return $discovered;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function resolveConfiguredPaths(): array
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return [app_path('Tables')];
        }

        /** @var ConfigRepository $config */
        $config = $container->make('config');
        $configured = $config->get('tabula.typegen.paths', [app_path('Tables')]);

        if (is_string($configured) && $configured !== '') {
            return [$configured];
        }

        if (! is_array($configured)) {
            return [app_path('Tables')];
        }

        return array_values(array_filter(array_map('strval', $configured)));
    }

    private function resolveRegistry(): ?TableRouteRegistry
    {
        if ($this->registry !== null) {
            return $this->registry;
        }

        $container = Container::getInstance();

        return $container->bound(TableRouteRegistry::class)
            ? $container->make(TableRouteRegistry::class)
            : null;
    }

    private function isConcreteTableClass(string $className): bool
    {
        if (! class_exists($className) || ! is_subclass_of($className, AbstractTable::class)) {
            return false;
        }

        return ! (new ReflectionClass($className))->isAbstract();
    }

    private function extractClassFromFile(string $path): ?string
    {
        $contents = $this->files->get($path);
        $tokens = token_get_all($contents);
        $namespace = '';
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if (! is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $nsParts = [];

                for ($j = $i + 1; $j < $count; $j++) {
                    if ($tokens[$j] === ';' || $tokens[$j] === '{') {
                        break;
                    }

                    if (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_STRING, T_NAME_QUALIFIED], true)) {
                        $nsParts[] = $tokens[$j][1];
                    }
                }

                $namespace = implode('\\', $nsParts);
            }

            if ($token[0] === T_CLASS) {
                $prevMeaningful = null;

                for ($p = $i - 1; $p >= 0; $p--) {
                    if (is_array($tokens[$p]) && $tokens[$p][0] === T_WHITESPACE) {
                        continue;
                    }

                    $prevMeaningful = $tokens[$p];

                    break;
                }

                if ($prevMeaningful === '::' || (is_array($prevMeaningful) && $prevMeaningful[0] === T_NEW)) {
                    continue;
                }

                for ($j = $i + 1; $j < $count; $j++) {
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                        continue;
                    }

                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                        $className = $tokens[$j][1];

                        return $namespace !== '' ? $namespace.'\\'.$className : $className;
                    }

                    break;
                }
            }
        }

        return null;
    }
}
