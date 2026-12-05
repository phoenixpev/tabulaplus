<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\ActionGroup;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Routing\TableRouteRegistry;
use Tabula\TableBuilder;

/**
 * Prints a structured diagnostic overview for any AbstractTable: drivers, routes, columns, filters, tabs, actions, and SQL.
 */
final class InspectTableCommand extends Command
{
    protected $signature = 'tabula:inspect
                            {table : Table class name or FQCN}';

    protected $description = 'Inspect an AbstractTable definition, drivers, routes, and compiled sample SQL';

    public function __construct(
        private readonly TableDiscoverer $discoverer,
        private readonly TableRouteRegistry $registry,
        private readonly TableQueryEngine $engine,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $tableArg = (string) $this->argument('table');
        $tableClass = $this->discoverer->resolveClass($tableArg);

        if ($tableClass === null) {
            $this->error("Table [{$tableArg}] could not be resolved.");

            return self::FAILURE;
        }

        $request = Request::create('/');
        /** @var AbstractTable<mixed> $table */
        $table = $this->laravel->make($tableClass);
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);

        $this->info("Table: {$tableClass}");
        $this->line('Name: '.$table->name().' (schema v'.$table->schemaVersion().')');
        $this->line('Transport: '.$config->getTransport()->value);
        $this->line('Pagination: '.$config->getPaginationMode()->value.' (per page: '.$config->getDefaultPerPage().')');
        $this->line('Count Strategy: '.$config->getCountStrategy()->value);
        $this->line('Preference Driver: '.$config->getPreferenceDriver().' | State Driver: '.$config->getStateDriver());
        $this->line('Read Connection: '.($config->getReadConnection() ?? 'default').' | Row Key Encoder: '.$config->getRowKeyEncoder());
        $this->line('Policy Binding: '.($config->usesPolicy() ? ($config->getPolicyClass() ?? 'auto') : 'manual authorize()'));

        $guardrails = $config->getGuardrails();
        $this->line(sprintf(
            'Guardrails: maxExecutionMs=%s, maxFilterCount=%s, maxSearchTerms=%s, throttle=%s',
            $guardrails?->getMaxExecutionMs() ?? 'null',
            $guardrails?->getMaxFilterCount() ?? 'null',
            $guardrails?->getMaxSearchTerms() ?? 'null',
            $guardrails?->getThrottle() ?? 'none',
        ));

        $dataSource = $table->dataSource();

        if ($dataSource !== null) {
            $caps = $dataSource->capabilities();
            $this->line('DataSource: '.$dataSource::class.sprintf(
                ' (search=%s, sort=%s, filter=%s, cursor=%s, summaries=%s, tabCounts=%s)',
                $caps->search ? 'yes' : 'no',
                $caps->sort ? 'yes' : 'no',
                $caps->filter ? 'yes' : 'no',
                $caps->cursorPagination ? 'yes' : 'no',
                $caps->summaries ? 'yes' : 'no',
                $caps->tabCounts ? 'yes' : 'no',
            ));
        } else {
            try {
                $model = $table->query()->getModel();
                $this->line('DataSource: Eloquent ('.$model::class.' -> table '.$model->getTable().')');
            } catch (\Throwable $e) {
                $this->warn('DataSource: Eloquent query error: '.$e->getMessage());
            }
        }

        $definitions = $this->registry->definitionsForTable($tableClass);

        if ($definitions === []) {
            $this->line('Routes: none mounted');
        } else {
            $this->line('Routes:');

            foreach ($definitions as $def) {
                $this->line("  - prefix={$def->routeNamePrefix} uri={$def->uri}");
            }
        }

        $this->line('Columns ('.count($builder->columns()).'):');

        foreach ($builder->columns() as $col) {
            $flags = [];

            if ($col->isSortable()) {
                $flags[] = 'sortable';
            }

            if ($col->isSearchable()) {
                $flags[] = 'searchable';
            }

            if ($col->isDynamic()) {
                $flags[] = 'dynamic';
            }

            if ($col->hasJsonPath()) {
                $flags[] = 'json:'.$col->getJsonPath();
            }

            if ($col->hasSummarizers()) {
                $flags[] = 'summaries:'.count($col->getSummarizers());
            }

            $this->line(sprintf(
                '  - %s [%s] (%s)',
                $col->getKey(),
                $col->getComponent()->component(),
                $flags !== [] ? implode(', ', $flags) : 'display',
            ));
        }

        $this->line('Filters ('.count($builder->filters()).'):');

        foreach ($builder->filters() as $filter) {
            $extra = $filter->getDependsOn() !== null ? ' depends_on='.$filter->getDependsOn() : '';
            $this->line("  - {$filter->getKey()} ({$filter->type()}{$extra})");
        }

        $this->line('Tabs ('.count($builder->tabs()).'):');

        foreach ($builder->tabs() as $tab) {
            $this->line("  - {$tab->getKey()} ({$tab->getLabel()})");
        }

        $headerCount = count(ActionGroup::flatten($builder->headerActions()));
        $rowCount = count(ActionGroup::flatten($builder->rowActions()));
        $bulkCount = count(ActionGroup::flatten($builder->bulkActions()));
        $this->line("Actions: header={$headerCount}, row={$rowCount}, bulk={$bulkCount}");

        if ($dataSource === null) {
            try {
                $context = new TableQueryContext(
                    table: $table,
                    config: $config,
                    state: new TableQueryState,
                    request: $request,
                    visibleColumns: $builder->columns(),
                    visibleFilters: $builder->filters(),
                    endpoint: 'inspect',
                );
                $query = $this->engine->buildScopedQuery($context, forListing: true);
                $this->line('Sample SQL: '.$query->toSql());
                $this->line('Bindings: '.json_encode($query->getBindings(), JSON_THROW_ON_ERROR));
            } catch (\Throwable $e) {
                $this->warn('Unable to compile sample SQL: '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
