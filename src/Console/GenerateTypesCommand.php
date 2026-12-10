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
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\CheckboxCell;
use Tabula\Components\Cells\ProgressCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\HasRelationFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Filters\TrashedFilter;
use Tabula\TableBuilder;

/**
 * Generates strict TypeScript .d.ts definitions (Cells, Filters, Row, Payload) for discovered AbstractTable classes.
 */
final class GenerateTypesCommand extends Command
{
    protected $signature = 'tabula:types
                            {--output= : Output TypeScript declaration file path}
                            {--path=* : Directories to scan for AbstractTable subclasses}
                            {--check : Verify existing file matches generated output without modifying it}';

    protected $description = 'Generate strict TypeScript definitions for Tabula tables';

    public function __construct(
        private readonly Filesystem $files,
        private readonly TableDiscoverer $discoverer,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $pathsOpt = $this->option('path');
        $paths = is_array($pathsOpt) && $pathsOpt !== []
            ? array_values(array_map('strval', $pathsOpt))
            : null;

        $classes = $this->discoverer->discover($paths);
        $outputPath = $this->resolveOutputPath();
        $generated = $this->buildDeclarations($classes);

        if ((bool) $this->option('check')) {
            if (! $this->files->exists($outputPath)) {
                $this->error("Type definition file [{$outputPath}] does not exist. Run php artisan tabula:types.");

                return self::FAILURE;
            }

            $existing = $this->files->get($outputPath);

            if ($existing !== $generated) {
                $this->error("Type definitions in [{$outputPath}] are out of date. Run php artisan tabula:types.");

                return self::FAILURE;
            }

            $this->info("Type definitions in [{$outputPath}] are up to date (".count($classes).' tables).');

            return self::SUCCESS;
        }

        $this->files->ensureDirectoryExists(dirname($outputPath));
        $this->files->put($outputPath, $generated);

        $this->info('Generated TypeScript definitions for '.count($classes)." tables at [{$outputPath}].");

        return self::SUCCESS;
    }

    private function resolveOutputPath(): string
    {
        $opt = $this->option('output');

        if (is_string($opt) && trim($opt) !== '') {
            return trim($opt);
        }

        $configured = config('tabula.typegen.output');

        return is_string($configured) && $configured !== ''
            ? $configured
            : $this->laravel->resourcePath('js/types/tabula.d.ts');
    }

    /**
     * @param  list<class-string<AbstractTable>>  $classes
     */
    private function buildDeclarations(array $classes): string
    {
        $request = Request::create('/');
        $usedTypeNames = [];
        $usesAttachmentCell = false;
        $bodyLines = [];

        foreach ($classes as $className) {
            /** @var AbstractTable<mixed> $table */
            $table = $this->laravel->make($className);
            $config = $table->resolveConfig();
            $builder = TableBuilder::resolve($table, $config, $request);

            $baseName = $this->uniqueTypePrefix(class_basename($className), $usedTypeNames);
            $hasDynamic = false;
            $cellProps = [];

            foreach ($builder->columns() as $column) {
                if ($column->isDynamic()) {
                    $hasDynamic = true;

                    continue;
                }

                if ($column->getComponent() instanceof AttachmentCell) {
                    $usesAttachmentCell = true;
                }

                $tsKey = $this->formatTsKey($column->getKey());
                $tsType = $this->resolveColumnTsType($column);
                $cellProps[] = "    {$tsKey}: {$tsType};";
            }

            if ($hasDynamic) {
                $bodyLines[] = "export type {$baseName}Cells = {";

                foreach ($cellProps as $prop) {
                    $bodyLines[] = $prop;
                }

                $bodyLines[] = '} & Record<string, unknown>;';
            } else {
                $bodyLines[] = "export interface {$baseName}Cells {";

                foreach ($cellProps as $prop) {
                    $bodyLines[] = $prop;
                }

                $bodyLines[] = '}';
            }

            $bodyLines[] = '';
            $bodyLines[] = "export interface {$baseName}Filters {";

            foreach ($builder->filters() as $filter) {
                $tsKey = $this->formatTsKey($filter->getKey());
                $tsType = $this->resolveFilterTsType($filter);
                $bodyLines[] = "    {$tsKey}?: {$tsType} | undefined;";
            }

            $bodyLines[] = '}';
            $bodyLines[] = '';
            $bodyLines[] = "export type {$baseName}Row = TableRow<{$baseName}Cells>;";
            $bodyLines[] = "export type {$baseName}Payload = TableInitialPayload<{$baseName}Cells, {$baseName}Row>;";
            $bodyLines[] = '';
        }

        $imports = $usesAttachmentCell
            ? 'AttachmentCellValue, FilterValue, TableInitialPayload, TableRow'
            : 'FilterValue, TableInitialPayload, TableRow';

        $lines = [
            '// Auto-generated by `php artisan tabula:types`. Do not edit manually.',
            '',
            "import type { {$imports} } from '@tabula';",
            '',
        ];

        return implode("\n", array_merge($lines, $bodyLines));
    }

    /**
     * @param  array<string, bool>  $used
     */
    private function uniqueTypePrefix(string $candidate, array &$used): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_]/', '', Str::studly($candidate)) ?: 'GeneratedTable';

        if (! isset($used[$clean])) {
            $used[$clean] = true;

            return $clean;
        }

        $i = 2;

        while (isset($used[$clean.$i])) {
            $i++;
        }

        $unique = $clean.$i;
        $used[$unique] = true;

        return $unique;
    }

    private function formatTsKey(string $key): string
    {
        return preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $key) === 1
            ? $key
            : json_encode($key, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  Column<mixed>  $column
     */
    private function resolveColumnTsType(Column $column): string
    {
        $component = $column->getComponent();

        if ($component instanceof AttachmentCell) {
            return 'AttachmentCellValue | null';
        }

        if ($component instanceof TagListCell || ($component instanceof SelectCell && $component->isMultiple())) {
            return 'string[]';
        }

        if ($column instanceof BooleanColumn
            || $component instanceof ToggleCell
            || $component instanceof CheckboxCell) {
            return 'boolean';
        }

        if ($column instanceof NumberColumn
            || $column instanceof MoneyColumn
            || $component instanceof ProgressCell) {
            return 'number | null';
        }

        return 'string | null';
    }

    /**
     * @param  Filter<Model>  $filter
     */
    private function resolveFilterTsType(Filter $filter): string
    {
        if ($filter instanceof SelectFilter) {
            return $filter->isMultiple() ? 'string[]' : 'string | null';
        }

        if ($filter instanceof TrashedFilter) {
            return 'string | null';
        }

        if ($filter instanceof BooleanFilter) {
            return 'boolean | null';
        }

        if ($filter instanceof DateRangeFilter) {
            return '{ from?: string; to?: string } | { preset: string } | null';
        }

        if ($filter instanceof NumberRangeFilter) {
            return '{ min?: number; max?: number } | null';
        }

        if ($filter instanceof HasRelationFilter) {
            return "'has' | 'doesnt_have' | { op: 'gte' | 'lte' | 'eq'; count: number } | null";
        }

        return 'FilterValue';
    }
}
