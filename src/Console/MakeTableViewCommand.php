<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * Artisan command scaffolding a custom TableViewMode PHP class and optional Vue view mode component.
 */
final class MakeTableViewCommand extends Command
{
    protected $signature = 'make:table-view
                            {name : The view mode class name (e.g. Heatmap or Sales/Heatmap)}
                            {--vue : Also scaffold a typed Vue 3 ViewModeComponentProps component}
                            {--force : Overwrite existing files if they already exist}';

    protected $description = 'Create a new custom Tabula view mode class and optional Vue layout component';

    public function __construct(
        private readonly Filesystem $files,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $rawName = trim((string) $this->argument('name'));
        $normalized = ltrim(str_replace('/', '\\', $rawName), '\\');
        $segments = explode('\\', $normalized);
        $baseName = array_pop($segments);

        if ($baseName === '') {
            $this->error('View mode name cannot be empty.');

            return self::FAILURE;
        }

        $className = str_ends_with($baseName, 'View') ? $baseName : $baseName.'View';
        $stem = preg_replace('/View$/', '', $className) ?: $className;
        $modeKey = Str::snake($stem);
        $modeLabel = Str::headline($stem);
        $componentKey = 'app:view-'.Str::kebab($stem);

        $subNamespace = $segments !== [] ? '\\'.implode('\\', $segments) : '';
        $namespace = 'App\\Tables\\Views'.$subNamespace;
        $relativePath = ($segments !== [] ? implode('/', $segments).'/' : '').$className.'.php';
        $phpPath = $this->laravel->path('Tables/Views/'.$relativePath);

        if ($this->files->exists($phpPath) && ! (bool) $this->option('force')) {
            $this->error("View mode [{$phpPath}] already exists. Use --force to overwrite.");

            return self::FAILURE;
        }

        $phpStub = $this->files->get($this->resolveStubPath('table-view.php.stub'));
        $phpContent = str_replace(
            ['{{ namespace }}', '{{ class }}', '{{ modeKey }}', '{{ modeLabel }}', '{{ componentKey }}'],
            [$namespace, $className, $modeKey, $modeLabel, $componentKey],
            $phpStub,
        );

        $this->files->ensureDirectoryExists(dirname($phpPath));
        $this->files->put($phpPath, $phpContent);
        $this->info("PHP view mode [{$namespace}\\{$className}] created at [{$phpPath}].");

        if ((bool) $this->option('vue')) {
            $vueRelative = ($segments !== [] ? implode('/', $segments).'/' : '').$className.'.vue';
            $vuePath = $this->laravel->resourcePath('js/components/tables/views/'.$vueRelative);

            if ($this->files->exists($vuePath) && ! (bool) $this->option('force')) {
                $this->error("Vue view mode component [{$vuePath}] already exists. Use --force to overwrite.");

                return self::FAILURE;
            }

            $vueStub = $this->files->get($this->resolveStubPath('table-view.vue.stub'));
            $vueContent = str_replace(
                ['{{ modeKey }}', '{{ modeLabel }}', '{{ componentKey }}'],
                [$modeKey, $modeLabel, $componentKey],
                $vueStub,
            );

            $this->files->ensureDirectoryExists(dirname($vuePath));
            $this->files->put($vuePath, $vueContent);
            $this->info("Vue view mode component created at [{$vuePath}] (key: '{$componentKey}').");
        }

        return self::SUCCESS;
    }

    private function resolveStubPath(string $stub): string
    {
        $custom = $this->laravel->basePath("stubs/tabula/{$stub}");

        if ($this->files->exists($custom)) {
            return $custom;
        }

        return dirname(__DIR__, 2)."/stubs/{$stub}";
    }
}
