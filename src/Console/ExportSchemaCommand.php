<?php

declare(strict_types=1);

namespace Tabula\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\CountColumn;
use Tabula\Columns\ExistsColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\SumColumn;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\HasRelationFilter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\Routing\TableRouteRegistry;
use Tabula\TableBuilder;

/**
 * Artisan command exporting JSON Schema (Draft 2020-12) or OpenAPI 3.1 fragments for Tabula tables.
 */
final class ExportSchemaCommand extends Command
{
    protected $signature = 'tabula:schema
                            {table? : Table class FQCN, short name, or snake table name}
                            {--format=json-schema : Output format (json-schema or openapi)}
                            {--all : Export schemas for all discovered tables}
                            {--output= : Write output JSON to a file instead of stdout}
                            {--path=* : Directories to scan for AbstractTable subclasses}';

    protected $description = 'Export JSON Schema (Draft 2020-12) or OpenAPI 3.1 fragments for Tabula tables';

    public function __construct(
        private readonly Filesystem $files,
        private readonly TableDiscoverer $discoverer,
        private readonly TableRouteRegistry $registry,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $format = strtolower(trim((string) $this->option('format')));

        if (! in_array($format, ['json-schema', 'openapi'], true)) {
            $this->error("Unsupported format [{$format}]. Expected json-schema or openapi.");

            return self::FAILURE;
        }

        $pathsOpt = $this->option('path');
        $paths = is_array($pathsOpt) && $pathsOpt !== []
            ? array_values(array_map('strval', $pathsOpt))
            : null;

        $classes = $this->resolveTargetTables($paths);

        if ($classes === null) {
            return self::FAILURE;
        }

        if ($classes === []) {
            $this->error('No AbstractTable classes found to export.');

            return self::FAILURE;
        }

        $payload = $format === 'openapi'
            ? $this->buildOpenApiDocument($classes)
            : $this->buildJsonSchemaDocument($classes);

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $outputOpt = $this->option('output');

        if (is_string($outputOpt) && trim($outputOpt) !== '') {
            $path = trim($outputOpt);
            $this->files->ensureDirectoryExists(dirname($path));
            $this->files->put($path, $json."\n");
            $this->info("Exported {$format} definition to [{$path}].");

            return self::SUCCESS;
        }

        $this->line($json);

        return self::SUCCESS;
    }

    /**
     * @param  list<string>|null  $paths
     * @return list<class-string<AbstractTable>>|null
     */
    private function resolveTargetTables(?array $paths): ?array
    {
        $target = $this->argument('table');
        $all = (bool) $this->option('all');

        if (! $all && is_string($target) && trim($target) !== '') {
            $raw = trim($target);

            if (class_exists($raw) && is_subclass_of($raw, AbstractTable::class)) {
                return [$raw];
            }

            foreach ($this->discoverer->discover($paths) as $candidate) {
                /** @var AbstractTable<mixed> $instance */
                $instance = $this->laravel->make($candidate);

                if ($candidate === $raw
                    || class_basename($candidate) === $raw
                    || $instance->name() === $raw) {
                    return [$candidate];
                }
            }

            $this->error("Table [{$raw}] could not be found.");

            return null;
        }

        return $this->discoverer->discover($paths);
    }

    /**
     * @param  list<class-string<AbstractTable>>  $classes
     * @return array<string, mixed>
     */
    private function buildJsonSchemaDocument(array $classes): array
    {
        $request = Request::create('/');
        $defs = [];

        foreach ($classes as $className) {
            $schemas = $this->buildTableComponentSchemas($className, $request);

            foreach ($schemas as $name => $def) {
                $defs[$name] = $def;
            }
        }

        $root = [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => 'Tabula Tables Schema',
            'type' => 'object',
            '$defs' => $defs,
        ];

        if (count($classes) === 1) {
            /** @var AbstractTable<mixed> $single */
            $single = $this->laravel->make($classes[0]);
            $prefix = $this->schemaPrefix($classes[0], $single);
            $root['$ref'] = '#/$defs/'.$prefix.'Row';
        }

        return $root;
    }

    /**
     * @param  list<class-string<AbstractTable>>  $classes
     * @return array<string, mixed>
     */
    private function buildOpenApiDocument(array $classes): array
    {
        $request = Request::create('/');
        $schemas = [];
        $paths = [];

        foreach ($classes as $className) {
            /** @var AbstractTable<mixed> $table */
            $table = $this->laravel->make($className);
            $prefix = $this->schemaPrefix($className, $table);

            foreach ($this->buildTableComponentSchemas($className, $request) as $name => $schema) {
                $schemas[$name] = $schema;
            }

            $def = $this->registry->definitionsForTable($className)[0] ?? null;
            $basePath = $def !== null ? '/'.ltrim($def->uri, '/') : '/'.$table->name();

            $paths[$basePath] = [
                'get' => [
                    'operationId' => "get{$prefix}Table",
                    'summary' => "Fetch {$table->name()} table rows & schema",
                    'parameters' => [
                        ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1]],
                        ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer']],
                        ['name' => 'search', 'in' => 'query', 'schema' => ['type' => 'string']],
                    ],
                    'responses' => [
                        '200' => [
                            'description' => 'Table wire envelope',
                            'content' => [
                                'application/json' => [
                                    'schema' => ['$ref' => "#/components/schemas/{$prefix}Payload"],
                                ],
                            ],
                        ],
                    ],
                ],
            ];
        }

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Tabula API Schema',
                'version' => '1.0.0',
            ],
            'paths' => $paths,
            'components' => [
                'schemas' => $schemas,
            ],
        ];
    }

    /**
     * @param  class-string<AbstractTable>  $className
     * @return array<string, array<string, mixed>>
     */
    private function buildTableComponentSchemas(string $className, Request $request): array
    {
        /** @var AbstractTable<mixed> $table */
        $table = $this->laravel->make($className);
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);
        $prefix = $this->schemaPrefix($className, $table);

        $cellProperties = [];
        $hasDynamic = false;

        foreach ($builder->columns() as $column) {
            if ($column->isDynamic()) {
                $hasDynamic = true;
                $prop = $this->columnJsonSchema($column);
                $prop['x-tabula-dynamic'] = true;
                $cellProperties[$column->getKey()] = $prop;

                continue;
            }

            $cellProperties[$column->getKey()] = $this->columnJsonSchema($column);
        }

        $cellsSchema = [
            'type' => 'object',
            'properties' => $cellProperties,
            'additionalProperties' => $hasDynamic,
        ];

        if ($hasDynamic) {
            $cellsSchema['x-tabula-dynamic'] = true;
        }

        $filterProperties = [];

        foreach ($builder->filters() as $filter) {
            $filterProperties[$filter->getKey()] = $this->filterJsonSchema($filter, $request);
        }

        $rowSchema = [
            'type' => 'object',
            'required' => ['_key', 'cells'],
            'properties' => [
                '_key' => ['type' => 'string'],
                '_ref' => ['type' => ['string', 'null']],
                '_version' => ['type' => ['string', 'null']],
                '_tone' => ['type' => ['string', 'null']],
                '_url' => ['type' => ['string', 'null']],
                '_pinned' => ['type' => ['string', 'null'], 'enum' => ['top', 'bottom', null]],
                'cells' => $cellsSchema,
            ],
        ];

        $filtersSchema = [
            'type' => 'object',
            'properties' => $filterProperties,
            'additionalProperties' => false,
        ];

        $payloadSchema = [
            'type' => 'object',
            'properties' => [
                'contract_version' => ['type' => 'integer'],
                'schema_hash' => ['type' => 'string'],
                'data' => [
                    'type' => 'array',
                    'items' => $rowSchema,
                ],
                'meta' => ['type' => 'object'],
                'state' => ['type' => 'object'],
            ],
        ];

        return [
            "{$prefix}Cells" => $cellsSchema,
            "{$prefix}Filters" => $filtersSchema,
            "{$prefix}Row" => $rowSchema,
            "{$prefix}Payload" => $payloadSchema,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function schemaPrefix(string $className, AbstractTable $table): string
    {
        if (! str_contains($className, '@anonymous')) {
            return Str::studly(class_basename($className));
        }

        return Str::studly($table->name()).'Table';
    }

    /**
     * @param  Column<mixed>  $column
     * @return array<string, mixed>
     */
    private function columnJsonSchema(Column $column): array
    {
        $component = $column->getComponent();
        $schema = [];

        if ($component instanceof TagListCell) {
            $schema['type'] = 'array';
            $schema['items'] = ['type' => 'string'];
        } elseif ($column instanceof BooleanColumn
            || $column instanceof ExistsColumn
            || $component instanceof ToggleCell
            || $component instanceof CheckboxCell) {
            $schema['type'] = 'boolean';
        } elseif ($column instanceof NumberColumn
            || $column instanceof MoneyColumn
            || $column instanceof CountColumn
            || $column instanceof SumColumn
            || $component instanceof ProgressCell) {
            $schema['type'] = ['number', 'null'];
        } else {
            $schema['type'] = ['string', 'null'];
        }

        if ($column->getDescription() !== null) {
            $schema['description'] = $column->getDescription();
        }

        return $schema;
    }

    /**
     * @param  Filter<Model>  $filter
     * @return array<string, mixed>
     */
    private function filterJsonSchema(Filter $filter, Request $request): array
    {
        if ($filter instanceof MultiSelectFilter) {
            $items = ['type' => 'string'];
            $schema = $filter->toSchema($request);
            $options = is_array($schema['options'] ?? null) ? $schema['options'] : [];

            if (! $filter->isAsync() && $options !== []) {
                $items['enum'] = array_values(array_map(
                    static fn (array $opt): string => (string) ($opt['value'] ?? ''),
                    array_filter($options, 'is_array'),
                ));
            }

            return [
                'type' => 'array',
                'items' => $items,
            ];
        }

        if ($filter instanceof SelectFilter) {
            $result = ['type' => ['string', 'null']];
            $schema = $filter->toSchema($request);
            $options = is_array($schema['options'] ?? null) ? $schema['options'] : [];

            if (! $filter->isAsync() && $options !== []) {
                $result['enum'] = array_values(array_map(
                    static fn (array $opt): string => (string) ($opt['value'] ?? ''),
                    array_filter($options, 'is_array'),
                ));
            }

            return $result;
        }

        return match (true) {
            $filter instanceof TrashedFilter => [
                'type' => ['string', 'null'],
                'enum' => ['with', 'only', null],
            ],
            $filter instanceof BooleanFilter => [
                'type' => ['boolean', 'null'],
            ],
            $filter instanceof NumberRangeFilter => [
                'type' => ['object', 'null'],
                'properties' => [
                    'min' => ['type' => ['number', 'null']],
                    'max' => ['type' => ['number', 'null']],
                ],
            ],
            $filter instanceof DateRangeFilter => [
                'type' => ['object', 'null'],
                'properties' => [
                    'from' => ['type' => ['string', 'null'], 'format' => 'date'],
                    'to' => ['type' => ['string', 'null'], 'format' => 'date'],
                    'preset' => ['type' => ['string', 'null']],
                ],
            ],
            $filter instanceof HasRelationFilter => [
                'type' => ['string', 'object', 'null'],
            ],
            default => ['type' => ['object', 'string', 'array', 'null']],
        };
    }
}
