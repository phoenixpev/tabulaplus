<?php

declare(strict_types=1);

namespace Tabula\Ai\Formulas;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Ai\AiConfig;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Components\Cells\BooleanCell;
use Tabula\Components\Cells\DateCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Contracts\ProvidesFormulaBridgeConfig;
use Tabula\DataSources\EloquentDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Query\TableQueryEngine;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;

/**
 * Zero-hard-coupling bridge between FEAT-09 AI authoring and FEAT-08 formula columns
 * (falling back cleanly to ProvidesFormulaBridgeConfig plugins + SafeFormulaEngine when FEAT-08 is absent).
 */
final class AiFormulaBridge
{
    public function isAvailable(): bool
    {
        return class_exists('Tabula\\Formulas\\FormulaReferenceResolver')
            && class_exists('Tabula\\Formulas\\FormulaParser');
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function resolveConfig(AbstractTable $table, TableConfig $config, Request $request): ?FormulaBridgeConfig
    {
        $builder = TableBuilder::resolve($table, $config, $request);

        if (method_exists($builder, 'formulaColumnsConfig')) {
            $native = $builder->formulaColumnsConfig();

            if (is_object($native)) {
                return $this->adaptNativeConfig($native, $request);
            }
        }

        if (method_exists($config, 'getFormulaColumnsConfig')) {
            $native = $config->getFormulaColumnsConfig();

            if (is_object($native)) {
                return $this->adaptNativeConfig($native, $request);
            }
        }

        foreach ($config->getPlugins() as $plugin) {
            if ($plugin instanceof ProvidesFormulaBridgeConfig) {
                $bridgeConfig = $plugin->resolveFormulaBridgeConfig($request);

                if ($bridgeConfig instanceof FormulaBridgeConfig) {
                    return $bridgeConfig;
                }
            }
        }

        return null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function hasFormulaConfig(AbstractTable $table, TableConfig $config, Request $request): bool
    {
        return $this->resolveConfig($table, $config, $request) !== null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function canAuthor(AbstractTable $table, TableConfig $config, AiConfig $aiConfig, Request $request): bool
    {
        if (! $aiConfig->allowsFormulaColumns()) {
            return false;
        }

        $bridgeConfig = $this->resolveConfig($table, $config, $request);

        if ($bridgeConfig === null || ! $bridgeConfig->authorizedToManage) {
            return false;
        }

        return PolicyResolver::authorizeAi($aiConfig, 'formula_columns', $table, $config, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function resolveFilteredReferenceContext(
        TableBuilder $builder,
        AbstractTable $table,
        FormulaBridgeConfig $bridgeConfig,
        AiConfig $aiConfig,
        Request $request,
    ): FormulaReferenceMetadata {
        $aiExcluded = array_flip($aiConfig->getExcludedColumns());

        if ($this->isAvailable() && $bridgeConfig->nativeConfig !== null) {
            /** @var class-string $resolverClass */
            $resolverClass = 'Tabula\\Formulas\\FormulaReferenceResolver';
            $nativeResolver = Container::getInstance()->make($resolverClass);
            /** @var object $nativeCtx */
            $nativeCtx = $nativeResolver->resolve($builder, $request, $bridgeConfig->nativeConfig);

            $allowedColumns = [];
            $columnMeta = [];

            /** @var array<string, Column<mixed>> $nativeAllowed */
            $nativeAllowed = property_exists($nativeCtx, 'allowedColumns') && is_array($nativeCtx->allowedColumns)
                ? $nativeCtx->allowedColumns
                : [];
            /** @var array<string, mixed> $nativeMeta */
            $nativeMeta = property_exists($nativeCtx, 'metadataByKey') && is_array($nativeCtx->metadataByKey)
                ? $nativeCtx->metadataByKey
                : (property_exists($nativeCtx, 'columnMetadata') && is_array($nativeCtx->columnMetadata)
                    ? $nativeCtx->columnMetadata
                    : []);

            foreach ($nativeAllowed as $colKey => $column) {
                if ($column->isSensitive()
                    || $column->getComponent() instanceof MaskedTextCell
                    || isset($aiExcluded[$colKey])) {
                    continue;
                }

                $allowedColumns[$colKey] = $column;
                $rawMeta = $nativeMeta[$colKey] ?? null;
                $columnMeta[$colKey] = $this->normalizeNativeColumnMeta($colKey, $column, $rawMeta, $table);
            }

            return new FormulaReferenceMetadata(
                allowedColumns: $allowedColumns,
                columnMeta: $columnMeta,
                nativeContext: $nativeCtx,
            );
        }

        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $bridgeExcluded = array_flip($bridgeConfig->excludedColumns);
        $allowedSet = $bridgeConfig->allowedReferenceColumns !== null
            ? array_flip($bridgeConfig->allowedReferenceColumns)
            : null;
        $isSqlDataSource = $this->isSqlDataSource($table);

        $allowedColumns = [];
        $columnMeta = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request)) {
                continue;
            }

            if ($column->isSensitive() || $column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $colKey = $column->getKey();

            if (isset($sensitiveKeys[$colKey])
                || TableQueryEngine::matchesSensitiveTarget($colKey, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getAttribute(), $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($column->getJsonPath(), $sensitiveAttributes)) {
                continue;
            }

            if (is_a($column, 'Tabula\\Columns\\FormulaColumn')
                || ($column->getMeta()['origin'] ?? null) === 'formula') {
                continue;
            }

            if (isset($bridgeExcluded[$colKey]) || isset($aiExcluded[$colKey])) {
                continue;
            }

            if ($allowedSet !== null && ! isset($allowedSet[$colKey])) {
                continue;
            }

            $sqlCompilable = $isSqlDataSource
                && $column->getValueResolver() === null
                && ! (str_contains($column->getAttribute(), '.') && $column->getJsonPath() === null);

            $entry = [
                'key' => $colKey,
                'label' => $column->getLabel(),
                'value_type' => $this->inferValueType($column),
                'sql_compilable' => $sqlCompilable,
            ];

            if ($column->getDescription() !== null) {
                $entry['description'] = $column->getDescription();
            }

            if ($column->getUnit() !== null) {
                $entry['unit'] = $column->getUnit();
            }

            $allowedColumns[$colKey] = $column;
            $columnMeta[$colKey] = $entry;
        }

        return new FormulaReferenceMetadata(
            allowedColumns: $allowedColumns,
            columnMeta: $columnMeta,
            nativeContext: null,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     referenceable_columns: list<array{
     *         key: string,
     *         label: string,
     *         value_type: string,
     *         sql_compilable: bool,
     *         description?: string,
     *         unit?: string,
     *     }>,
     *     functions: list<array{
     *         name: string,
     *         signature: string,
     *         min_args: int,
     *         max_args: int,
     *         description: string,
     *         sql_compilable: bool,
     *     }>,
     *     allow_sql_sort: bool,
     *     max_expression_length: int,
     *     max_ast_depth: int,
     *     max_ast_nodes: int,
     *     default_currency: string,
     * }
     */
    public function buildFormulaSchemaPayload(
        TableBuilder $builder,
        AbstractTable $table,
        ?FormulaBridgeConfig $bridgeConfig,
        AiConfig $aiConfig,
        Request $request,
    ): array {
        $referenceableColumns = $bridgeConfig !== null
            ? $this->resolveFilteredReferenceContext($builder, $table, $bridgeConfig, $aiConfig, $request)->toSchemaColumns()
            : [];

        $functions = $this->resolveFunctionCatalog();
        $defaultCurrency = strtoupper(trim(ContainerConfig::string('tabula.defaults.currency', 'USD')));

        if (preg_match('/^[A-Z]{3}$/', $defaultCurrency) !== 1) {
            $defaultCurrency = 'USD';
        }

        return [
            'referenceable_columns' => $referenceableColumns,
            'functions' => $functions,
            'allow_sql_sort' => $bridgeConfig?->allowSqlCompilation ?? false,
            'max_expression_length' => $bridgeConfig?->maxExpressionLength ?? ContainerConfig::int('tabula.formulas.max_expression_length', 1024, min: 1),
            'max_ast_depth' => $bridgeConfig?->maxAstDepth ?? ContainerConfig::int('tabula.formulas.max_ast_depth', 12, min: 1),
            'max_ast_nodes' => $bridgeConfig?->maxAstNodes ?? ContainerConfig::int('tabula.formulas.max_ast_nodes', 64, min: 1),
            'default_currency' => $defaultCurrency,
        ];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function resolveSqlDriverName(AbstractTable $table): string
    {
        $dataSource = $table->dataSource();

        if ($dataSource !== null && ! $dataSource instanceof EloquentDataSource && ! $dataSource instanceof QueryBuilderDataSource) {
            return 'array';
        }

        try {
            return $table->query()->getConnection()->getDriverName();
        } catch (Throwable) {
            return 'array';
        }
    }

    /**
     * @return list<array{
     *     name: string,
     *     signature: string,
     *     min_args: int,
     *     max_args: int,
     *     description: string,
     *     sql_compilable: bool,
     * }>
     */
    private function resolveFunctionCatalog(): array
    {
        if (class_exists('Tabula\\Formulas\\FormulaParser')) {
            /** @var class-string $parserClass */
            $parserClass = 'Tabula\\Formulas\\FormulaParser';

            foreach (['FUNCTION_SPECS', 'ALLOWED_FUNCTIONS'] as $constName) {
                if (defined("{$parserClass}::{$constName}")) {
                    /** @var mixed $specs */
                    $specs = constant("{$parserClass}::{$constName}");

                    if (is_array($specs) && $specs !== []) {
                        $out = [];

                        foreach ($specs as $name => $spec) {
                            if (! is_array($spec)) {
                                continue;
                            }

                            $canonical = strtoupper((string) ($spec['name'] ?? $name));
                            $fallback = SafeFormulaEngine::FUNCTION_SPECS[$canonical] ?? null;

                            $out[] = [
                                'name' => $canonical,
                                'signature' => is_string($spec['signature'] ?? null) ? $spec['signature'] : ($fallback['signature'] ?? $canonical.'()'),
                                'min_args' => is_int($spec['min_args'] ?? null)
                                    ? $spec['min_args']
                                    : (is_int($spec['min'] ?? null) ? $spec['min'] : ($fallback['min_args'] ?? 1)),
                                'max_args' => is_int($spec['max_args'] ?? null)
                                    ? $spec['max_args']
                                    : (is_int($spec['max'] ?? null) ? $spec['max'] : ($fallback['max_args'] ?? 8)),
                                'description' => is_string($spec['description'] ?? null) ? $spec['description'] : ($fallback['description'] ?? ''),
                                'sql_compilable' => (bool) ($spec['sql_compilable'] ?? ($fallback['sql_compilable'] ?? false)),
                            ];
                        }

                        if ($out !== []) {
                            return $out;
                        }
                    }
                }
            }
        }

        return SafeFormulaEngine::functionCatalog();
    }

    private function adaptNativeConfig(object $nativeConfig, Request $request): FormulaBridgeConfig
    {
        $authorized = match (true) {
            method_exists($nativeConfig, 'canManage') => (bool) $nativeConfig->canManage($request),
            method_exists($nativeConfig, 'isAuthorizedToManage') => (bool) $nativeConfig->isAuthorizedToManage($request),
            method_exists($nativeConfig, 'isAuthorized') => (bool) $nativeConfig->isAuthorized($request),
            default => false,
        };

        $allowSql = method_exists($nativeConfig, 'allowsSqlCompilation')
            ? (bool) $nativeConfig->allowsSqlCompilation()
            : false;

        $excluded = [];

        foreach (['getExcludedColumns', 'getExcludedReferenceColumns'] as $method) {
            if (method_exists($nativeConfig, $method)) {
                $raw = $nativeConfig->{$method}();

                if (is_array($raw)) {
                    $excluded = array_values(array_map('strval', $raw));
                }

                break;
            }
        }

        $allowed = null;

        foreach (['getAllowedReferenceColumns'] as $method) {
            if (method_exists($nativeConfig, $method)) {
                $raw = $nativeConfig->{$method}();

                if (is_array($raw)) {
                    $allowed = array_values(array_map('strval', $raw));
                }

                break;
            }
        }

        $maxColumns = method_exists($nativeConfig, 'getMaxColumns')
            ? max(1, (int) $nativeConfig->getMaxColumns())
            : ContainerConfig::int('tabula.formulas.max_columns_per_table', 10, min: 1);

        return new FormulaBridgeConfig(
            authorizedToManage: $authorized,
            allowSqlCompilation: $allowSql,
            excludedColumns: $excluded,
            allowedReferenceColumns: $allowed,
            maxColumns: $maxColumns,
            maxExpressionLength: ContainerConfig::int('tabula.formulas.max_expression_length', 1024, min: 1),
            maxAstDepth: ContainerConfig::int('tabula.formulas.max_ast_depth', 12, min: 1),
            maxAstNodes: ContainerConfig::int('tabula.formulas.max_ast_nodes', 64, min: 1),
            maxStringLength: ContainerConfig::int('tabula.formulas.max_string_length', 4096, min: 1),
            nativeConfig: $nativeConfig,
        );
    }

    /**
     * @param  Column<mixed>  $column
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     key: string,
     *     label: string,
     *     value_type: string,
     *     sql_compilable: bool,
     *     description?: string,
     *     unit?: string,
     * }
     */
    private function normalizeNativeColumnMeta(string $colKey, Column $column, mixed $rawMeta, AbstractTable $table): array
    {
        $metaArr = is_array($rawMeta) ? $rawMeta : (is_object($rawMeta) ? get_object_vars($rawMeta) : []);
        $isSql = $this->isSqlDataSource($table)
            && $column->getValueResolver() === null
            && ! (str_contains($column->getAttribute(), '.') && $column->getJsonPath() === null);

        $entry = [
            'key' => (string) ($metaArr['key'] ?? $colKey),
            'label' => (string) ($metaArr['label'] ?? $column->getLabel()),
            'value_type' => is_string($metaArr['value_type'] ?? $metaArr['valueType'] ?? null)
                ? (string) ($metaArr['value_type'] ?? $metaArr['valueType'])
                : $this->inferValueType($column),
            'sql_compilable' => (bool) ($metaArr['sql_compilable'] ?? $metaArr['sqlCompilable'] ?? $isSql),
        ];

        $description = $metaArr['description'] ?? $column->getDescription();

        if (is_string($description) && $description !== '') {
            $entry['description'] = $description;
        }

        $unit = $metaArr['unit'] ?? $column->getUnit();

        if (is_string($unit) && $unit !== '') {
            $entry['unit'] = $unit;
        }

        return $entry;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function isSqlDataSource(AbstractTable $table): bool
    {
        $dataSource = $table->dataSource();

        return $dataSource === null
            || $dataSource instanceof EloquentDataSource
            || $dataSource instanceof QueryBuilderDataSource;
    }

    /**
     * @param  Column<mixed>  $column
     */
    private function inferValueType(Column $column): string
    {
        $cfType = $column->getMeta()['custom_field_type'] ?? null;

        if (is_string($cfType)) {
            if (in_array($cfType, ['number', 'money', 'boolean', 'date'], true)) {
                return $cfType;
            }

            if (in_array($cfType, ['text', 'select', 'multiselect'], true)) {
                return 'text';
            }
        }

        $component = $column->getComponent();

        if ($column instanceof MoneyColumn || $component instanceof MoneyCell) {
            return 'money';
        }

        if ($column instanceof NumberColumn || $component instanceof NumberCell) {
            return 'number';
        }

        if ($column instanceof BooleanColumn || $component instanceof BooleanCell) {
            return 'boolean';
        }

        if ($column instanceof DateColumn || $component instanceof DateCell) {
            return 'date';
        }

        if ($component instanceof TextCell) {
            return 'text';
        }

        return 'unknown';
    }
}
