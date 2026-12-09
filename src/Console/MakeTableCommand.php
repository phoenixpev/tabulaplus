<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use Tabula\Columns\AutoColumns;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\DateColumn;
use Tabula\Columns\EnumColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Console\Concerns\ResolvesTableStubs;
use Tabula\Console\Generator\ModelRelationDiscoverer;
use Tabula\Console\Generator\TableGenerationOrchestrator;
use Tabula\Console\Generator\TableSchemaIntrospector;
use Throwable;

/**
 * Artisan command scaffolding a new AbstractTable class with explicit authorize(), model introspection, or schema generation.
 */
final class MakeTableCommand extends Command
{
    use ResolvesTableStubs;

    protected $signature = 'make:table
                            {name : The table class name (e.g. OrdersTable or Admin/OrdersTable)}
                            {--model= : The Eloquent model to query and introspect columns from}
                            {--table= : Database table name to introspect via the schema-to-table generator}
                            {--from-table= : Alias for --table}
                            {--connection= : Database connection name (used with --table/--model schema generation)}
                            {--no-model : Force QueryBuilderDataSource fallback even if a matching model exists}
                            {--with-relations : Include BelongsTo and HasMany count columns}
                            {--no-relations : Disable BelongsTo relation wiring}
                            {--with-counts : Include incoming HasMany CountColumn aggregates}
                            {--with-filters : Generate starter filters from schema and enum casts}
                            {--with-actions : Generate starter row and bulk actions}
                            {--include-foreign-keys : Keep raw *_id columns alongside BelongsTo columns}
                            {--include-sensitive : Include non-credential sensitive columns using MaskedTextCell}
                            {--route : Output a ready-to-paste Route::table() registration snippet}
                            {--page= : Output a ready-to-paste Inertia Vue 3 <DataTable> page snippet}
                            {--dry-run : Print generated PHP to stdout without writing files}
                            {--interactive : Interactively customize columns, relations, and filters}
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

        if ($this->shouldUseSchemaGenerator()) {
            return $this->handleSchemaGeneration($rawName, $className);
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

    private function shouldUseSchemaGenerator(): bool
    {
        $rawTable = $this->option('table') ?: $this->option('from-table');
        $rawPage = $this->input->getOption('page');
        $pageRequested = $rawPage !== false && ($rawPage !== null || $this->input->hasParameterOption('--page', true));

        return (is_string($rawTable) && trim($rawTable) !== '')
            || (is_string($this->option('connection')) && trim((string) $this->option('connection')) !== '')
            || (bool) $this->option('no-model')
            || (bool) $this->option('with-relations')
            || (bool) $this->option('no-relations')
            || (bool) $this->option('with-counts')
            || (bool) $this->option('with-filters')
            || (bool) $this->option('with-actions')
            || (bool) $this->option('include-foreign-keys')
            || (bool) $this->option('include-sensitive')
            || (bool) $this->option('dry-run')
            || (bool) $this->option('interactive')
            || $pageRequested;
    }

    private function handleSchemaGeneration(string $rawName, string $className): int
    {
        $rawTable = $this->option('table') ?: $this->option('from-table');
        $table = is_string($rawTable) && trim($rawTable) !== '' ? trim($rawTable) : null;

        $rawConn = $this->option('connection');
        $connection = is_string($rawConn) && trim($rawConn) !== '' ? trim($rawConn) : null;

        $modelOption = $this->option('model');
        $modelArg = is_string($modelOption) && trim($modelOption) !== '' ? trim($modelOption) : null;
        $noModel = (bool) $this->option('no-model');

        if ($table === null) {
            if ($modelArg !== null && ! $noModel) {
                /** @var ModelRelationDiscoverer $discoverer */
                $discoverer = $this->laravel->make(ModelRelationDiscoverer::class);
                $resolvedModel = $discoverer->resolveExplicitModel($modelArg);

                if ($resolvedModel === null) {
                    $this->error("Model [{$modelArg}] could not be resolved to a concrete Eloquent Model subclass.");

                    return self::FAILURE;
                }

                try {
                    /** @var Model $modelInstance */
                    $modelInstance = (new ReflectionClass($resolvedModel))->newInstance();
                    $modelConn = $modelInstance->getConnectionName();
                    $connection ??= $modelConn;
                    $rawModelTable = $modelInstance->getTable();
                    $prefix = (string) DB::connection($connection)->getTablePrefix();
                    $table = ($prefix !== '' && str_starts_with($rawModelTable, $prefix))
                        ? substr($rawModelTable, strlen($prefix))
                        : $rawModelTable;
                } catch (Throwable $e) {
                    $this->error("Could not inspect model [{$resolvedModel}]: {$e->getMessage()}");

                    return self::FAILURE;
                }
            } else {
                /** @var TableSchemaIntrospector $introspector */
                $introspector = $this->laravel->make(TableSchemaIntrospector::class);

                try {
                    $validatedConn = $introspector->validateConnection($connection);
                } catch (InvalidArgumentException $e) {
                    $this->error($e->getMessage());

                    return self::FAILURE;
                }

                $stem = preg_replace('/Table$/', '', $className) ?: $className;
                $snake = Str::snake($stem);
                $candidates = array_values(array_unique([
                    Str::plural($snake),
                    $snake,
                    Str::singular($snake),
                ]));

                foreach ($candidates as $candidate) {
                    try {
                        if ($introspector->tableExists($candidate, $validatedConn)) {
                            $table = $candidate;

                            break;
                        }
                    } catch (InvalidArgumentException) {
                        continue;
                    }
                }

                if ($table === null && (bool) $this->option('interactive') && $this->input->isInteractive()) {
                    $available = $introspector->listTableNames($validatedConn);

                    if ($available !== []) {
                        $table = (string) $this->choice('Select database table to scaffold from', $available);
                    }
                }

                if ($table === null) {
                    $this->error("Could not infer database table for [{$rawName}]. Pass --table=<table> or --model=<Model>.");

                    return self::FAILURE;
                }
            }
        }

        $rawPage = $this->input->getOption('page');
        $pageRequested = $rawPage !== false && ($rawPage !== null || $this->input->hasParameterOption('--page', true));

        /** @var TableGenerationOrchestrator $orchestrator */
        $orchestrator = $this->laravel->make(TableGenerationOrchestrator::class);

        return $orchestrator->run($this, $this->input, [
            'table' => $table,
            'name' => $rawName,
            'connection' => $connection,
            'model' => $modelArg,
            'no_model' => $noModel,
            'with_relations' => (bool) $this->option('with-relations'),
            'no_relations' => (bool) $this->option('no-relations'),
            'with_counts' => (bool) $this->option('with-counts'),
            'with_filters' => (bool) $this->option('with-filters'),
            'with_actions' => (bool) $this->option('with-actions'),
            'include_foreign_keys' => (bool) $this->option('include-foreign-keys'),
            'include_sensitive' => (bool) $this->option('include-sensitive'),
            'route' => (bool) $this->option('route'),
            'page_requested' => $pageRequested,
            'page' => is_string($rawPage) ? $rawPage : null,
            'dry_run' => (bool) $this->option('dry-run'),
            'interactive' => (bool) $this->option('interactive'),
            'force' => (bool) $this->option('force'),
        ]);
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
}
