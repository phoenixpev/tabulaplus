<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Tabula\Console\Generator\TableGenerationOrchestrator;

/**
 * Artisan command scaffolding a Pint-clean, index-aware AbstractTable directly from a database table schema.
 */
final class GenerateTableCommand extends Command
{
    protected $signature = 'tabula:generate
        {table : Database table name (supports schema.table on PostgreSQL)}
        {--name= : Generated table class name (default: StudlyPlural + Table, e.g. OrdersTable)}
        {--connection= : Database connection name (default: application default connection)}
        {--model= : Explicit Eloquent model class or short name (e.g. Order or App\Models\Order)}
        {--no-model : Skip Eloquent model auto-discovery and generate a QueryBuilderDataSource table}
        {--with-relations : Discover BelongsTo display columns and HasMany count columns (enabled by default for BelongsTo; use --no-relations to disable)}
        {--no-relations : Disable relationship discovery and emit raw table columns}
        {--with-counts : Include incoming HasMany CountColumn aggregates (Eloquent only)}
        {--with-filters : Generate starter filters for enums, booleans, dates, money, and BelongsTo FKs}
        {--with-actions : Generate starter row/bulk actions (DeleteAction, ExportSelectedAction)}
        {--include-foreign-keys : Keep raw *_id columns even when replaced by a BelongsTo relation column}
        {--include-sensitive : Include non-credential sensitive columns wrapped in MaskedTextCell}
        {--route : Print a ready-to-paste Route::table() snippet}
        {--page= : Print a ready-to-paste Inertia Vue 3 <DataTable> page snippet (optional path label, e.g. Orders/Index)}
        {--dry-run : Print generated PHP and inspection summary to stdout without writing files}
        {--interactive : Interactively pick columns, relations, filters, and plugins before generating}
        {--force : Overwrite an existing table class file}';

    protected $description = 'Generate an AbstractTable class from an existing database table schema';

    public function handle(): int
    {
        $rawPage = $this->input->getOption('page');
        $pageRequested = $rawPage !== false && ($rawPage !== null || $this->input->hasParameterOption('--page', true));

        /** @var TableGenerationOrchestrator $orchestrator */
        $orchestrator = $this->laravel->make(TableGenerationOrchestrator::class);

        return $orchestrator->run($this, $this->input, [
            'table' => (string) $this->argument('table'),
            'name' => $this->option('name'),
            'connection' => $this->option('connection'),
            'model' => $this->option('model'),
            'no_model' => (bool) $this->option('no-model'),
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
}
