<?php

declare(strict_types=1);

namespace Tabula\Console\Generator;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\Console\Input\InputInterface;
use Tabula\Console\Generator\Data\DiscoveredModel;
use Tabula\Console\Generator\Data\TableBlueprint;
use Tabula\Console\Generator\Data\TableSchemaSnapshot;
use Tabula\Support\ContainerConfig;

/**
 * Shared CLI workflow driving schema introspection, interactive prompts, dry-run preview, file writing, and snippets.
 *
 * @internal
 */
final class TableGenerationOrchestrator
{
    public function __construct(
        private readonly Filesystem $files,
        private readonly TableSchemaIntrospector $introspector,
        private readonly ModelRelationDiscoverer $modelDiscoverer,
        private readonly SensitiveColumnClassifier $sensitiveClassifier,
        private readonly TableBlueprintBuilder $blueprintBuilder,
        private readonly TableCodeGenerator $codeGenerator,
    ) {}

    /**
     * @param  array{
     *     table: string,
     *     name?: string|null,
     *     connection?: string|null,
     *     model?: string|null,
     *     no_model?: bool,
     *     with_relations?: bool,
     *     no_relations?: bool,
     *     with_counts?: bool,
     *     with_filters?: bool,
     *     with_actions?: bool,
     *     include_foreign_keys?: bool,
     *     include_sensitive?: bool,
     *     route?: bool,
     *     page_requested?: bool,
     *     page?: string|null,
     *     dry_run?: bool,
     *     interactive?: bool,
     *     force?: bool,
     * }  $options
     */
    public function run(Command $command, InputInterface $input, array $options): int
    {
        $rawConnection = $options['connection'] ?? null;
        $connection = is_string($rawConnection) && trim($rawConnection) !== '' ? trim($rawConnection) : null;

        try {
            $validatedConn = $this->introspector->validateConnection($connection);
            $validatedTable = $this->introspector->validateTableIdentifier((string) $options['table']);
        } catch (InvalidArgumentException $e) {
            $command->error($e->getMessage());

            return Command::FAILURE;
        }

        if (! $this->introspector->tableExists($validatedTable, $validatedConn)) {
            $command->error("Database table [{$validatedTable}] does not exist.");
            $available = $this->introspector->listTableNames($validatedConn);

            if ($available !== []) {
                $suggestion = $this->suggestClosestTable($validatedTable, $available);

                if ($suggestion !== null) {
                    $command->line("Did you mean [{$suggestion}]?");
                }

                $command->line('Available tables: '.implode(', ', array_slice($available, 0, 20)));
            }

            return Command::FAILURE;
        }

        $noRelations = (bool) ($options['no_relations'] ?? false);
        $withRelationsExplicit = (bool) ($options['with_relations'] ?? false);
        $withCounts = (bool) ($options['with_counts'] ?? false);
        $includeIncoming = ! $noRelations && ($withRelationsExplicit || $withCounts);

        $snapshot = $this->introspector->introspect($validatedTable, $validatedConn, $includeIncoming);

        $rawName = isset($options['name']) && is_string($options['name']) ? trim($options['name']) : null;
        $resolvedTarget = $this->resolveTargetLocation($rawName, $snapshot);

        if ($resolvedTarget === null) {
            $command->error('Generated table class name is invalid.');

            return Command::FAILURE;
        }

        [$namespace, $className, $targetPath, $subSegments] = $resolvedTarget;

        $dryRun = (bool) ($options['dry_run'] ?? false);
        $force = (bool) ($options['force'] ?? false);
        $isInteractive = (bool) ($options['interactive'] ?? false) && $input->isInteractive();

        if (! $dryRun && ! $isInteractive && ! $force && $this->files->exists($targetPath)) {
            $command->error("Table [{$targetPath}] already exists. Use --force to overwrite.");

            return Command::FAILURE;
        }

        $noModel = (bool) ($options['no_model'] ?? false);
        $modelOption = isset($options['model']) && is_string($options['model']) && trim($options['model']) !== ''
            ? trim($options['model'])
            : null;

        $discoveredModel = null;
        $multipleModelMatches = [];
        $modelMismatchWarning = null;

        if (! $noModel) {
            if ($modelOption !== null) {
                $resolvedModelClass = $this->modelDiscoverer->resolveExplicitModel($modelOption);

                if ($resolvedModelClass === null) {
                    $command->error("Model [{$modelOption}] could not be resolved to a concrete Eloquent Model subclass.");

                    return Command::FAILURE;
                }

                $discoveredModel = $this->modelDiscoverer->inspectModel($resolvedModelClass, $validatedConn, $snapshot);

                if ($discoveredModel->table !== $snapshot->table) {
                    $modelMismatchWarning = "Model [{$discoveredModel->fqcn}] uses table [{$discoveredModel->table}], which differs from introspected table [{$snapshot->table}].";
                }
            } else {
                $matchingModels = $this->modelDiscoverer->findModelsForTable($snapshot->table, $validatedConn, $snapshot);

                if (count($matchingModels) > 1) {
                    $multipleModelMatches = $matchingModels;
                }

                $discoveredModel = $matchingModels[0] ?? null;
            }
        }

        $withFilters = (bool) ($options['with_filters'] ?? false);
        $withActions = (bool) ($options['with_actions'] ?? false);
        $includeForeignKeys = (bool) ($options['include_foreign_keys'] ?? false);
        $includeSensitive = (bool) ($options['include_sensitive'] ?? false);
        $routeRequested = (bool) ($options['route'] ?? false);
        $pageRequested = (bool) ($options['page_requested'] ?? false);
        $rawPage = isset($options['page']) && is_string($options['page']) ? trim($options['page']) : null;

        $excludedColumns = [];
        $includedSensitiveColumns = [];

        if ($isInteractive) {
            $chosenName = trim((string) $command->ask('Table class name', $className));

            if ($chosenName !== '' && $chosenName !== $className) {
                $recomputed = $this->resolveTargetLocation(
                    ($subSegments !== [] ? implode('/', $subSegments).'/' : '').$chosenName,
                    $snapshot,
                );

                if ($recomputed === null) {
                    $command->error("Table class name [{$chosenName}] is invalid.");

                    return Command::FAILURE;
                }

                [$namespace, $className, $targetPath, $subSegments] = $recomputed;
            }

            if (count($multipleModelMatches) > 1 && ! $noModel && $modelOption === null) {
                $choices = [];

                foreach ($multipleModelMatches as $match) {
                    $choices[] = $match->fqcn;
                }

                $choices[] = 'None (QueryBuilderDataSource)';
                $selectedChoice = (string) $command->choice(
                    'Multiple Eloquent models match this table. Choose a data source',
                    $choices,
                    0,
                );

                $discoveredModel = null;

                foreach ($multipleModelMatches as $match) {
                    if ($match->fqcn === $selectedChoice) {
                        $discoveredModel = $match;

                        break;
                    }
                }

                $multipleModelMatches = [];
            }

            if ($discoveredModel !== null) {
                if ($discoveredModel->belongsTo !== []) {
                    $includeBelongsTo = $command->confirm('Include discovered BelongsTo relation columns?', ! $noRelations);

                    if (! $includeBelongsTo) {
                        $noRelations = true;
                    }
                }

                if (! $noRelations && $discoveredModel->hasMany !== []) {
                    $withCounts = $command->confirm(
                        'Include HasMany CountColumn aggregates?',
                        $withCounts || $withRelationsExplicit,
                    );
                }
            }

            $excludeRaw = (string) $command->ask('Columns to exclude (comma-separated, leave blank for none)', '');

            if (trim($excludeRaw) !== '') {
                $excludedColumns = array_values(array_filter(array_map(
                    static fn (string $s): string => trim($s),
                    explode(',', $excludeRaw),
                )));
            }

            if (! $includeSensitive) {
                $extraPatterns = array_values(array_filter(array_map(
                    'strval',
                    ContainerConfig::array('tabula.generator.extra_sensitive_patterns'),
                )));

                foreach ($snapshot->columns as $col) {
                    $cast = $discoveredModel?->scalarCasts[$col->name] ?? null;
                    $class = $this->sensitiveClassifier->classify($col->name, $discoveredModel?->hidden ?? [], $cast, $extraPatterns);

                    if ($class['status'] === SensitiveColumnClassifier::STATUS_SENSITIVE
                        && $command->confirm("Include sensitive column [{$col->name}] wrapped in MaskedTextCell?", false)) {
                        $includedSensitiveColumns[] = $col->name;
                    }
                }
            }

            $withFilters = $command->confirm('Generate starter filters (--with-filters)?', $withFilters);
            $withActions = $command->confirm('Generate starter actions (--with-actions)?', $withActions);
            $routeRequested = $command->confirm('Print Route::table() snippet (--route)?', $routeRequested);
            $pageRequested = $command->confirm('Print Vue 3 <DataTable> page snippet (--page)?', $pageRequested);
        }

        $blueprint = $this->blueprintBuilder->build($snapshot, $discoveredModel, [
            'namespace' => $namespace,
            'className' => $className,
            'targetPath' => $targetPath,
            'withRelations' => ! $noRelations,
            'withRelationsExplicit' => $withRelationsExplicit,
            'noRelations' => $noRelations,
            'withCounts' => $withCounts,
            'withFilters' => $withFilters,
            'withActions' => $withActions,
            'includeForeignKeys' => $includeForeignKeys,
            'includeSensitive' => $includeSensitive,
            'excludedColumns' => $excludedColumns,
            'includedSensitiveColumns' => $includedSensitiveColumns,
        ]);

        $notices = $blueprint->notices;
        $warnings = $blueprint->warnings;

        if ($modelMismatchWarning !== null) {
            $warnings[] = $modelMismatchWarning;
        }

        if (count($multipleModelMatches) > 1 && $discoveredModel !== null) {
            $others = array_values(array_filter(
                array_map(static fn (DiscoveredModel $m): string => $m->fqcn, $multipleModelMatches),
                static fn (string $fqcn): bool => $fqcn !== $discoveredModel->fqcn,
            ));
            $notices[] = "Multiple models matched [{$snapshot->table}]; selected [{$discoveredModel->fqcn}]. Other matches: ".implode(', ', $others).'.';
        }

        $stubPath = $this->resolveStubPath('table-generated.stub');
        $stubContent = $this->files->exists($stubPath) ? $this->files->get($stubPath) : null;
        $php = $this->codeGenerator->generatePhp($blueprint, $stubContent);

        $this->renderSummary($command, $blueprint, $notices, $warnings);

        $subDirPrefix = $subSegments !== [] ? implode('/', $subSegments).'/' : '';
        $studlyStem = preg_replace('/Table$/', '', $blueprint->className) ?: $blueprint->className;
        $resolvedPagePath = ($rawPage !== null && $rawPage !== '') ? $rawPage : "{$subDirPrefix}{$studlyStem}/Index";

        if ($dryRun) {
            $command->line('');
            $command->line("--- Preview: {$blueprint->targetPath} ---");
            $command->line($php);
            $this->printSnippets($command, $blueprint, $routeRequested, $pageRequested, $resolvedPagePath);

            return Command::SUCCESS;
        }

        if ($isInteractive && ! $command->confirm("Write generated table to [{$blueprint->targetPath}]?", true)) {
            $command->warn('Table generation cancelled.');

            return Command::SUCCESS;
        }

        if (! $force && $this->files->exists($blueprint->targetPath)) {
            $command->error("Table [{$blueprint->targetPath}] already exists. Use --force to overwrite.");

            return Command::FAILURE;
        }

        $this->files->ensureDirectoryExists(dirname($blueprint->targetPath));
        $this->files->put($blueprint->targetPath, $php);

        $command->info("Table [{$blueprint->namespace}\\{$blueprint->className}] created at [{$blueprint->targetPath}].");

        $this->printSnippets($command, $blueprint, $routeRequested, $pageRequested, $resolvedPagePath);

        return Command::SUCCESS;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: list<string>}|null
     */
    private function resolveTargetLocation(?string $rawName, TableSchemaSnapshot $snapshot): ?array
    {
        if ($rawName !== null && $rawName !== '') {
            $normalized = ltrim(str_replace('/', '\\', $rawName), '\\');
            $segments = array_values(array_filter(explode('\\', $normalized), static fn (string $s): bool => $s !== ''));

            if ($segments === []) {
                return null;
            }

            $className = array_pop($segments);
        } else {
            $segments = [];
            $className = Str::pluralStudly(Str::studly(str_replace('.', '_', $snapshot->displayTable))).'Table';
        }

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $className) !== 1) {
            return null;
        }

        foreach ($segments as $segment) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment) !== 1) {
                return null;
            }
        }

        $baseNs = trim(ContainerConfig::string('tabula.generator.table_namespace', 'App\\Tables'), '\\');
        $subNamespace = $segments !== [] ? '\\'.implode('\\', $segments) : '';
        $namespace = $baseNs.$subNamespace;

        $basePath = rtrim(ContainerConfig::nullableString('tabula.generator.table_path') ?? app()->path('Tables'), '/');
        $relativePath = ($segments !== [] ? implode('/', $segments).'/' : '').$className.'.php';
        $targetPath = $basePath.'/'.$relativePath;

        return [$namespace, $className, $targetPath, $segments];
    }

    /**
     * @param  list<string>  $notices
     * @param  list<string>  $warnings
     */
    private function renderSummary(
        Command $command,
        TableBlueprint $blueprint,
        array $notices,
        array $warnings,
    ): void {
        $connLabel = $blueprint->connection ?? 'default';
        $command->info("Tabula Schema Generator — Table: {$blueprint->table} (connection: {$connLabel}, driver: {$blueprint->driver})");

        if ($blueprint->model !== null) {
            $m = $blueprint->model;
            $command->line(sprintf(
                'Data source: Eloquent model %s (SoftDeletes: %s, Timestamps: %s, Policy: %s)',
                $m->fqcn,
                $m->usesSoftDeletes ? 'yes' : 'no',
                $m->usesTimestamps ? 'yes' : 'no',
                $m->hasPolicy ? 'yes' : 'no',
            ));
        } else {
            $command->line("Data source: QueryBuilderDataSource (connection: {$connLabel})");
        }

        $pkNote = $blueprint->hasCompositePrimaryKey ? 'composite fallback' : 'indexed';
        $command->line("Primary key: {$blueprint->primaryKey} ({$pkNote})");

        $pluginCount = ($blueprint->timestampsPlugin !== null ? 1 : 0) + ($blueprint->softDeletesPlugin ? 1 : 0);
        $command->line(sprintf(
            'Columns (%d generated, %d plugins, %d skipped):',
            count($blueprint->columns),
            $pluginCount,
            count($blueprint->skippedColumns),
        ));

        $rows = [];

        foreach ($blueprint->columns as $col) {
            $rows[] = [
                $col->key,
                class_basename($col->columnClass),
                $col->source,
                $col->sortableReason,
                $col->searchable ? 'yes' : 'no',
                $col->notes,
            ];
        }

        if ($rows !== []) {
            $command->table(
                ['Column / Key', 'Tabula Type', 'Source', 'Sortable', 'Searchable', 'Notes'],
                $rows,
            );
        }

        if ($pluginCount > 0) {
            $pluginParts = [];

            if ($blueprint->timestampsPlugin !== null) {
                $tp = $blueprint->timestampsPlugin;
                $tsCols = array_values(array_filter([
                    $tp['created'] ? 'created_at' : null,
                    $tp['updated'] ? 'updated_at' : null,
                ]));
                $pluginParts[] = sprintf(
                    'TimestampsPlugin (%s; sortable: %s)',
                    implode(', ', $tsCols),
                    $tp['sortable'] ? 'true' : 'false',
                );
            }

            if ($blueprint->softDeletesPlugin) {
                $pluginParts[] = 'SoftDeletesPlugin (deleted_at)';
            }

            $command->line('Plugins: '.implode(', ', $pluginParts));
        }

        if ($blueprint->skippedColumns !== []) {
            $command->line('Skipped / Redacted Columns:');

            foreach ($blueprint->skippedColumns as $skipped) {
                $hint = $skipped['hint'] !== null ? '; '.$skipped['hint'] : '';
                $command->line("  - {$skipped['name']} (excluded: {$skipped['reason']}{$hint})");
            }
        }

        foreach ($warnings as $warning) {
            $command->warn("[warning] {$warning}");
        }

        foreach ($notices as $notice) {
            $command->line("[notice] {$notice}");
        }
    }

    private function printSnippets(
        Command $command,
        TableBlueprint $blueprint,
        bool $routeRequested,
        bool $pageRequested,
        string $resolvedPagePath,
    ): void {
        if ($routeRequested) {
            $command->line('');
            $command->line('Add this route to routes/web.php:');
            $command->line($this->codeGenerator->generateRouteSnippet($blueprint, $pageRequested ? $resolvedPagePath : null));
        }

        if ($pageRequested) {
            $command->line('');
            $command->line("Inertia Vue 3 page snippet (resources/js/Pages/{$resolvedPagePath}.vue):");
            $command->line($this->codeGenerator->generatePageSnippet($blueprint, $resolvedPagePath));
        }
    }

    private function resolveStubPath(string $stub): string
    {
        $custom = app()->basePath("stubs/tabula/{$stub}");

        if ($this->files->exists($custom)) {
            return $custom;
        }

        return dirname(__DIR__, 3)."/stubs/{$stub}";
    }

    /**
     * @param  list<string>  $available
     */
    private function suggestClosestTable(string $target, array $available): ?string
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;

        foreach ($available as $candidate) {
            $distance = levenshtein(strtolower($target), strtolower($candidate));

            if ($distance < $bestDistance && $distance <= 3) {
                $bestDistance = $distance;
                $best = $candidate;
            }
        }

        return $best;
    }
}
