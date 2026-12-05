<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Tabula\Columns\AutoColumns;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;

/**
 * Artisan command scaffolding a new AbstractTable class with explicit authorize() and optional model introspection.
 */
final class MakeTableCommand extends Command
{
    protected $signature = 'make:table
                            {name : The table class name (e.g. OrdersTable)}
                            {--model= : The Eloquent model to query and introspect columns from}
                            {--route : Output a ready-to-paste Route::table() registration snippet}
                            {--force : Overwrite an existing table class if it already exists}';

    protected $description = 'Create a new Tabula table class';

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
        $className = array_pop($segments);

        if ($className === '') {
            $this->error('Table name cannot be empty.');

            return self::FAILURE;
        }

        $subNamespace = $segments !== [] ? '\\'.implode('\\', $segments) : '';
        $namespace = 'App\\Tables'.$subNamespace;
        $relativePath = ($segments !== [] ? implode('/', $segments).'/' : '').$className.'.php';
        $targetPath = $this->laravel->path('Tables/'.$relativePath);

        if ($this->files->exists($targetPath) && ! (bool) $this->option('force')) {
            $this->error("Table [{$targetPath}] already exists. Use --force to overwrite.");

            return self::FAILURE;
        }

        $modelOption = $this->option('model');
        $resolvedModel = is_string($modelOption) && trim($modelOption) !== ''
            ? $this->resolveModelClass(trim($modelOption))
            : null;

        if ($modelOption !== null && $modelOption !== '' && $resolvedModel === null) {
            $this->warn("Model [{$modelOption}] could not be resolved; scaffolding a generic query() stub.");
        }

        $imports = [];
        $columnsLines = [];

        if ($resolvedModel !== null) {
            $imports[] = "use {$resolvedModel};";
            $modelBase = class_basename($resolvedModel);
            $queryBody = "{$modelBase}::query()";

            $introspected = AutoColumns::from($resolvedModel)->toArray();

            if ($introspected === []) {
                $imports[] = 'use '.TextColumn::class.';';
                $columnsLines[] = "            TextColumn::make('id', 'ID')->sortable(),";
            } else {
                foreach ($introspected as $column) {
                    $colClass = $column::class;
                    $imports[] = "use {$colClass};";
                    $shortClass = class_basename($colClass);
                    $key = $column->getKey();

                    if ($column instanceof EnumColumn) {
                        $columnsLines[] = "            {$shortClass}::make('{$key}'),";
                    } elseif ($column instanceof NumberColumn || $column instanceof BooleanColumn || $column instanceof DateColumn || $column instanceof TextColumn) {
                        $columnsLines[] = "            {$shortClass}::make('{$key}')->sortable(),";
                    } else {
                        $columnsLines[] = "            {$shortClass}::make('{$key}'),";
                    }
                }
            }
        } else {
            $imports[] = 'use '.TextColumn::class.';';
            $queryBody = "// return YourModel::query();\n        return parent::query()";
            $columnsLines[] = "            TextColumn::make('id', 'ID')->sortable(),";
        }

        $imports = array_values(array_unique($imports));
        sort($imports);

        $stub = $this->files->get($this->resolveStubPath('table.stub'));
        $content = str_replace(
            ['{{ namespace }}', '{{ imports }}', '{{ class }}', '{{ queryBody }}', '{{ columnsBody }}'],
            [$namespace, implode("\n", $imports)."\n", $className, $queryBody, implode("\n", $columnsLines)],
            $stub,
        );

        $this->files->ensureDirectoryExists(dirname($targetPath));
        $this->files->put($targetPath, $content);

        $this->info("Table [{$namespace}\\{$className}] created at [{$targetPath}].");

        if ((bool) $this->option('route')) {
            $routeSlug = Str::kebab(preg_replace('/Table$/', '', $className) ?: $className);
            $routeName = Str::snake(preg_replace('/Table$/', '', $className) ?: $className);
            $this->line('');
            $this->line('Add this route to routes/web.php:');
            $this->line("Route::table('/{$routeSlug}', \\{$namespace}\\{$className}::class)->name('{$routeName}');");
        }

        return self::SUCCESS;
    }

    /**
     * @return class-string<Model>|null
     */
    private function resolveModelClass(string $model): ?string
    {
        $candidates = [
            ltrim($model, '\\'),
            'App\\Models\\'.ltrim($model, '\\'),
            'App\\'.ltrim($model, '\\'),
        ];

        foreach ($candidates as $candidate) {
            if (class_exists($candidate) && is_subclass_of($candidate, Model::class)) {
                /** @var class-string<Model> $candidate */
                return $candidate;
            }
        }

        return null;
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
