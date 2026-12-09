<?php

declare(strict_types=1);

namespace Tabula\Console\Generator;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Console\Generator\Data\BlueprintColumn;
use Tabula\Console\Generator\Data\BlueprintFilter;
use Tabula\Console\Generator\Data\TableBlueprint;
use Tabula\Contracts\DataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\NullsPosition;
use Tabula\Plugins\SoftDeletesPlugin;
use Tabula\Plugins\TimestampsPlugin;
use Tabula\Search\SearchConfig;
use Tabula\Sorting\SortByRelation;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;

/**
 * Deterministic, Pint-compliant PHP table source and Route::table() / Vue <DataTable> snippet generator.
 *
 * @internal
 */
final class TableCodeGenerator
{
    public function generatePhp(TableBlueprint $blueprint, ?string $stubContent = null): string
    {
        /** @var array<string, string> $imports */
        $imports = [];
        /** @var array<string, string> $usedShortNames */
        $usedShortNames = [];

        $import = static function (string $fqcn) use (&$imports, &$usedShortNames, $blueprint): string {
            $normalized = ltrim($fqcn, '\\');
            $lastSlash = strrpos($normalized, '\\');
            $ns = $lastSlash !== false ? substr($normalized, 0, $lastSlash) : '';
            $short = $lastSlash !== false ? substr($normalized, $lastSlash + 1) : $normalized;

            if ($ns === $blueprint->namespace) {
                return $short;
            }

            if (isset($imports[$normalized])) {
                return $imports[$normalized];
            }

            $lowerShort = strtolower($short);

            if (! isset($usedShortNames[$lowerShort])) {
                $imports[$normalized] = $short;
                $usedShortNames[$lowerShort] = $normalized;

                return $short;
            }

            $nsLeaf = $ns !== '' ? Str::studly(class_basename($ns)) : 'Imported';
            $alias = $nsLeaf.$short;
            $counter = 2;

            while (isset($usedShortNames[strtolower($alias)])) {
                $alias = $nsLeaf.$short.$counter;
                $counter++;
            }

            $imports[$normalized] = $alias;
            $usedShortNames[strtolower($alias)] = $normalized;

            return $alias;
        };

        $import(AbstractTable::class);

        $methods = [];
        $methods[] = $this->renderAuthorizeMethod($import);
        $methods[] = $blueprint->usesQueryBuilder
            ? $this->renderDataSourceMethod($blueprint, $import)
            : $this->renderQueryMethod($blueprint, $import);
        $methods[] = $this->renderConfigureMethod($blueprint, $import);

        if ($blueprint->searchColumns !== []) {
            $methods[] = $this->renderSearchMethod($blueprint, $import);
        }

        $methods[] = $this->renderColumnsMethod($blueprint, $import);

        if ($blueprint->filters !== []) {
            $methods[] = $this->renderFiltersMethod($blueprint, $import);
        }

        if ($blueprint->rowActions !== []) {
            $methods[] = $this->renderActionsMethod('rowActions', $blueprint->rowActions, $import);
        }

        if ($blueprint->bulkActions !== []) {
            $methods[] = $this->renderActionsMethod('bulkActions', $blueprint->bulkActions, $import);
        }

        $importLines = $this->formatImports($imports);
        $importsBlock = $importLines !== [] ? implode("\n", $importLines)."\n" : '';
        $body = implode("\n\n", $methods);

        if ($stubContent !== null && trim($stubContent) !== '') {
            $rendered = str_replace(
                ['{{ namespace }}', '{{ imports }}', '{{ class }}', '{{ body }}'],
                [$blueprint->namespace, $importsBlock, $blueprint->className, $body],
                $stubContent,
            );

            return rtrim($rendered)."\n";
        }

        $parts = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            "namespace {$blueprint->namespace};",
            '',
        ];

        if ($importLines !== []) {
            $parts[] = implode("\n", $importLines);
            $parts[] = '';
        }

        $parts[] = "final class {$blueprint->className} extends AbstractTable";
        $parts[] = '{';
        $parts[] = $body;
        $parts[] = '}';

        return implode("\n", $parts)."\n";
    }

    public function generateRouteSnippet(TableBlueprint $blueprint, ?string $pagePath = null): string
    {
        $fqcn = $blueprint->namespace.'\\'.$blueprint->className;
        $baseNs = trim(ContainerConfig::string('tabula.generator.table_namespace', 'App\\Tables'), '\\');
        $subPath = $baseNs !== '' && str_starts_with($blueprint->namespace, $baseNs.'\\')
            ? substr($blueprint->namespace, strlen($baseNs) + 1)
            : '';

        $stem = preg_replace('/Table$/', '', $blueprint->className) ?: $blueprint->className;
        $subSegments = $subPath !== '' ? explode('\\', $subPath) : [];
        $slugSegments = array_map(static fn (string $s): string => Str::kebab($s), $subSegments);
        $slugSegments[] = Str::kebab($stem);
        $routeSlug = implode('/', $slugSegments);

        $nameSegments = array_map(static fn (string $s): string => Str::snake($s), $subSegments);
        $nameSegments[] = Str::snake($stem);
        $routeName = implode('.', $nameSegments);

        $lines = [
            "use {$fqcn};",
            'use Illuminate\Support\Facades\Route;',
            '',
            "Route::table('/{$routeSlug}', {$blueprint->className}::class)",
        ];

        if ($pagePath !== null) {
            $lines[] = '    ->name('.$this->quote($routeName).')';
            $lines[] = '    ->withPage('.$this->quote($pagePath).');';
        } else {
            $lines[] = '    ->name('.$this->quote($routeName).');';
        }

        return implode("\n", $lines);
    }

    public function generatePageSnippet(TableBlueprint $blueprint, string $pagePath): string
    {
        return <<<'VUE'
<script setup lang="ts">
import { DataTable, type TableInitialPayload } from '@tabula'

const props = defineProps<{ table: TableInitialPayload }>()
</script>

<template>
    <DataTable :initial="props.table" />
</template>
VUE;
    }

    /**
     * @param  callable(string): string  $import
     */
    private function renderAuthorizeMethod(callable $import): string
    {
        $requestShort = $import(Request::class);

        return implode("\n", [
            "    public function authorize({$requestShort} \$request): bool",
            '    {',
            '        return $request->user() !== null;',
            '    }',
        ]);
    }

    /**
     * @param  callable(string): string  $import
     */
    private function renderQueryMethod(TableBlueprint $blueprint, callable $import): string
    {
        $builderShort = $import(Builder::class);
        $modelShort = $blueprint->model !== null ? $import($blueprint->model->fqcn) : 'Model';

        $lines = [
            "    public function query(): {$builderShort}",
            '    {',
        ];

        if ($blueprint->tenantColumns !== []) {
            $tenantCol = $blueprint->tenantColumns[0];
            $lines[] = "        // TODO: Scope query to the authenticated user's tenant (e.g. ->where(".$this->quote($tenantCol).', ...))';
        }

        $queryCall = "{$modelShort}::query()";

        if ($blueprint->eagerLoads !== []) {
            $loads = implode(', ', array_map($this->quote(...), $blueprint->eagerLoads));
            $queryCall .= "->with([{$loads}])";
        }

        $lines[] = "        return {$queryCall};";
        $lines[] = '    }';

        return implode("\n", $lines);
    }

    /**
     * @param  callable(string): string  $import
     */
    private function renderDataSourceMethod(TableBlueprint $blueprint, callable $import): string
    {
        $dataSourceShort = $import(DataSource::class);
        $qbShort = $import(QueryBuilderDataSource::class);
        $dbShort = $import(DB::class);

        $tableLiteral = $this->quote($blueprint->table);
        $keyLiteral = $this->quote($blueprint->primaryKey);

        $builderExpr = $blueprint->connection !== null
            ? "{$dbShort}::connection(".$this->quote($blueprint->connection).")->table({$tableLiteral})"
            : "{$dbShort}::table({$tableLiteral})";

        $lines = [
            "    public function dataSource(): ?{$dataSourceShort}",
            '    {',
        ];

        if ($blueprint->tenantColumns !== []) {
            $tenantCol = $blueprint->tenantColumns[0];
            $lines[] = "        // TODO: Scope query to the authenticated user's tenant (e.g. ->where(".$this->quote($tenantCol).', ...))';
        }

        if ($blueprint->hasCompositePrimaryKey) {
            $lines[] = '        // Composite primary key detected; verify row key uniqueness.';
        }

        $lines[] = "        return {$qbShort}::make(";
        $lines[] = "            static fn () => {$builderExpr},";
        $lines[] = "            keyColumn: {$keyLiteral},";
        $lines[] = '        );';
        $lines[] = '    }';

        return implode("\n", $lines);
    }

    /**
     * @param  callable(string): string  $import
     */
    private function renderConfigureMethod(TableBlueprint $blueprint, callable $import): string
    {
        $configShort = $import(TableConfig::class);

        $lines = [
            "    public function configure({$configShort} \$config): void",
            '    {',
            '        $config',
        ];

        if ($blueprint->usesQueryBuilder || $blueprint->primaryKey !== 'id') {
            $lines[] = '            ->rowKey('.$this->quote($blueprint->primaryKey).')';
        }

        $perPageStr = implode(', ', array_map('strval', $blueprint->perPageOptions));
        $lines[] = "            ->perPageOptions([{$perPageStr}])";

        $plugins = [];

        if ($blueprint->timestampsPlugin !== null) {
            $tsShort = $import(TimestampsPlugin::class);
            $tp = $blueprint->timestampsPlugin;
            $plugins[] = sprintf(
                '                new %s(created: %s, updated: %s, sortable: %s),',
                $tsShort,
                $tp['created'] ? 'true' : 'false',
                $tp['updated'] ? 'true' : 'false',
                $tp['sortable'] ? 'true' : 'false',
            );
        }

        if ($blueprint->softDeletesPlugin) {
            $sdShort = $import(SoftDeletesPlugin::class);
            $plugins[] = "                new {$sdShort},";
        }

        if ($plugins !== []) {
            $lines[] = "            ->defaultPerPage({$blueprint->defaultPerPage})";
            $lines[] = '            ->use(';

            foreach ($plugins as $pluginLine) {
                $lines[] = $pluginLine;
            }

            $lines[] = '            );';
        } else {
            $lines[] = "            ->defaultPerPage({$blueprint->defaultPerPage});";
        }

        if ($blueprint->usePolicyHint && $blueprint->model !== null) {
            $lines[] = '';
            $lines[] = "        // Policy detected for {$blueprint->model->fqcn}; uncomment to enforce model policy authorization:";
            $lines[] = '        // $config->usePolicy();';
        }

        $lines[] = '    }';

        return implode("\n", $lines);
    }

    /**
     * @param  callable(string): string  $import
     */
    private function renderSearchMethod(TableBlueprint $blueprint, callable $import): string
    {
        $searchShort = $import(SearchConfig::class);
        $cols = implode(', ', array_map($this->quote(...), $blueprint->searchColumns));

        return implode("\n", [
            "    public function search(): ?{$searchShort}",
            '    {',
            "        return {$searchShort}::make()",
            "            ->columns([{$cols}])",
            '            ->placeholder('.$this->quote($blueprint->searchPlaceholder).');',
            '    }',
        ]);
    }

    /**
     * @param  callable(string): string  $import
     */
    private function renderColumnsMethod(TableBlueprint $blueprint, callable $import): string
    {
        $lines = [
            '    public function columns(): array',
            '    {',
            '        return [',
        ];

        $hintsByAfterKey = [];
        $leadingHints = [];

        foreach ($blueprint->jsonCommentHints as $hint) {
            if ($hint['afterKey'] === null) {
                $leadingHints[] = $hint['name'];
            } else {
                $hintsByAfterKey[$hint['afterKey']][] = $hint['name'];
            }
        }

        foreach ($leadingHints as $jsonName) {
            $lines[] = "            // JSON column [{$jsonName}]: map specific fields via TextColumn::make('...')->jsonPath(".$this->quote("{$jsonName}->key").')';
        }

        foreach ($blueprint->columns as $col) {
            if ($col->comment !== null && $col->comment !== '') {
                $lines[] = "            // {$col->comment}";
            }

            foreach ($this->renderColumnLines($col, $import) as $colLine) {
                $lines[] = $colLine;
            }

            if (isset($hintsByAfterKey[$col->key])) {
                foreach ($hintsByAfterKey[$col->key] as $jsonName) {
                    $lines[] = "            // JSON column [{$jsonName}]: map specific fields via TextColumn::make('...')->jsonPath(".$this->quote("{$jsonName}->key").')';
                }
            }
        }

        $lines[] = '        ];';
        $lines[] = '    }';

        return implode("\n", $lines);
    }

    /**
     * @param  callable(string): string  $import
     * @return list<string>
     */
    private function renderColumnLines(BlueprintColumn $col, callable $import): array
    {
        $colShort = $import($col->columnClass);
        $head = "{$colShort}::make(".$this->quote($col->key).', '.$this->quote($col->label).')';

        $chains = [];

        if ($col->attribute !== $col->key && $col->relationAggregate === null) {
            $chains[] = '->attribute('.$this->quote($col->attribute).')';
        }

        if ($col->eagerLoads !== []) {
            $loads = implode(', ', array_map($this->quote(...), $col->eagerLoads));
            $chains[] = "->with([{$loads}])";
        }

        if ($col->relationAggregate !== null) {
            $chains[] = '->relation('.$this->quote($col->relationAggregate).')';
        }

        if ($col->enumClass !== null) {
            $enumShort = $import($col->enumClass);
            $chains[] = "->enum({$enumShort}::class)";
        }

        if ($col->cellComponent !== null) {
            $cellShort = $import($col->cellComponent);

            if ($col->cellMaxLength !== null) {
                $chains[] = "->component({$cellShort}::make()->maxLength({$col->cellMaxLength}))";
            } else {
                $chains[] = "->component({$cellShort}::make())";
            }
        }

        if ($col->inCents) {
            $chains[] = '->inCents()';
        }

        if ($col->currencyColumn !== null) {
            $chains[] = '->currencyColumn('.$this->quote($col->currencyColumn).')';
        }

        if ($col->decimals !== null) {
            $chains[] = "->decimals({$col->decimals})";
        }

        if ($col->format !== null) {
            $chains[] = '->format('.$this->quote($col->format).')';
        }

        if ($col->monospace) {
            $chains[] = '->monospace()';
        }

        if ($col->sortByRelation !== null) {
            $sortRelShort = $import(SortByRelation::class);
            $chains[] = sprintf(
                '->sortable(%s::belongsTo(%s, %s))',
                $sortRelShort,
                $this->quote($col->sortByRelation['relation']),
                $this->quote($col->sortByRelation['column']),
            );
        } elseif ($col->sortable) {
            $chains[] = '->sortable()';
        } elseif ($col->cellComponent === MaskedTextCell::class) {
            $chains[] = '->sortable(false)';
        }

        if ($col->defaultSort !== null) {
            $chains[] = '->defaultSort('.$this->quote($col->defaultSort).')';
        }

        if ($col->nullsLast) {
            $nullsShort = $import(NullsPosition::class);
            $chains[] = "->nulls({$nullsShort}::Last)";
        }

        if ($col->searchable) {
            $chains[] = '->searchable()';
        } elseif ($col->cellComponent === MaskedTextCell::class) {
            $chains[] = '->searchable(false)';
        }

        if ($col->hiddenByDefault) {
            $chains[] = '->hiddenByDefault()';
        }

        if (! $col->exportable) {
            $chains[] = '->exportable(false)';
        }

        $inline = '            '.$head.implode('', $chains).',';

        if (strlen($inline) <= 120 && $col->sortByRelation === null && $col->cellComponent === null) {
            return [$inline];
        }

        if ($chains === []) {
            return [$inline];
        }

        $result = ['            '.$head];
        $lastIndex = count($chains) - 1;

        foreach ($chains as $idx => $chain) {
            $suffix = $idx === $lastIndex ? ',' : '';
            $result[] = '                '.$chain.$suffix;
        }

        return $result;
    }

    /**
     * @param  callable(string): string  $import
     */
    private function renderFiltersMethod(TableBlueprint $blueprint, callable $import): string
    {
        $lines = [
            '    public function filters(): array',
            '    {',
            '        return [',
        ];

        foreach ($blueprint->filters as $filter) {
            foreach ($this->renderFilterLines($filter, $import) as $line) {
                $lines[] = $line;
            }
        }

        $lines[] = '        ];';
        $lines[] = '    }';

        return implode("\n", $lines);
    }

    /**
     * @param  callable(string): string  $import
     * @return list<string>
     */
    private function renderFilterLines(BlueprintFilter $filter, callable $import): array
    {
        $filterShort = $import($filter->filterClass);
        $head = "{$filterShort}::make(".$this->quote($filter->key).', '.$this->quote($filter->label).')';
        $chains = [];

        if ($filter->enumClass !== null) {
            $enumShort = $import($filter->enumClass);
            $chains[] = "->options({$enumShort}::class)";
        } elseif ($filter->staticOptions !== null) {
            $pairs = [];

            foreach ($filter->staticOptions as $k => $v) {
                $pairs[] = $this->quote((string) $k).' => '.$this->quote($v);
            }

            $chains[] = '->options(['.implode(', ', $pairs).'])';
        } elseif ($filter->asyncModelClass !== null) {
            $relModelShort = $import($filter->asyncModelClass);
            $valueKey = $this->quote($filter->asyncValueKey ?? 'id');
            $labelKey = $this->quote($filter->asyncLabelKey ?? 'name');
            $chains[] = "->asyncOptions(static fn () => {$relModelShort}::query(), valueKey: {$valueKey}, labelKey: {$labelKey})";
        } elseif ($filter->optionsFromQuery) {
            $chains[] = '->optionsFromQuery()';
        }

        if ($filter->searchable) {
            $chains[] = '->searchable()';
        }

        if ($filter->multiplier !== null) {
            $chains[] = "->multiplier({$filter->multiplier})";
        }

        if ($filter->whereDate) {
            $chains[] = '->whereDate()';
        }

        $inline = '            '.$head.implode('', $chains).',';

        if (strlen($inline) <= 120 && $filter->asyncModelClass === null) {
            return [$inline];
        }

        $result = ['            '.$head];
        $lastIndex = count($chains) - 1;

        foreach ($chains as $idx => $chain) {
            $suffix = $idx === $lastIndex ? ',' : '';
            $result[] = '                '.$chain.$suffix;
        }

        return $result;
    }

    /**
     * @param  list<array{actionClass: class-string, undoable: bool}>  $actions
     * @param  callable(string): string  $import
     */
    private function renderActionsMethod(string $methodName, array $actions, callable $import): string
    {
        $lines = [
            "    public function {$methodName}(): array",
            '    {',
            '        return [',
        ];

        foreach ($actions as $action) {
            $short = $import($action['actionClass']);
            $suffix = $action['undoable'] ? '->undoable()' : '';
            $lines[] = "            {$short}::make(){$suffix},";
        }

        $lines[] = '        ];';
        $lines[] = '    }';

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, string>  $imports
     * @return list<string>
     */
    private function formatImports(array $imports): array
    {
        uksort($imports, static function (string $a, string $b): int {
            $normA = str_replace('\\', "\0", $a);
            $normB = str_replace('\\', "\0", $b);

            return strcasecmp($normA, $normB);
        });

        $lines = [];

        foreach ($imports as $fqcn => $alias) {
            $short = class_basename($fqcn);
            $lines[] = $alias !== $short
                ? "use {$fqcn} as {$alias};"
                : "use {$fqcn};";
        }

        return $lines;
    }

    private function quote(string $value): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return var_export($value, true);
        }

        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }
}
