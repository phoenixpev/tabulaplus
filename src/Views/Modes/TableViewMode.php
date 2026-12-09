<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Traits\Macroable;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Query\DateWindowResolver;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Tabs\TableTab;

/**
 * Base class for extensible table layout view modes (Table, List, Split, Grid, Kanban, Calendar, Timeline, Map, Custom).
 */
abstract class TableViewMode
{
    use Macroable;

    protected bool $isDefault = false;

    protected bool|Closure $authorize = true;

    protected ?string $customLabel = null;

    protected ?string $customIcon = null;

    /** @var array<string, Closure> */
    protected array $undoHandlers = [];

    abstract public function key(): string;

    /**
     * @return string
     */
    abstract public function label();

    /**
     * @return string
     */
    abstract public function component();

    /**
     * @return string|null
     */
    public function icon()
    {
        return $this->customIcon;
    }

    public function default(bool $default = true): static
    {
        $this->isDefault = $default;

        return $this;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function authorize(bool|Closure $condition): static
    {
        $this->authorize = $condition;

        return $this;
    }

    public function isAuthorized(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        return (bool) ($this->authorize)($request);
    }

    public function withLabel(?string $label): static
    {
        $this->customLabel = $label;

        return $this;
    }

    public function withIcon(?string $icon): static
    {
        $this->customIcon = $icon;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaProps(Request $request): array
    {
        return [];
    }

    /**
     * Resolve schema props with optional table and config context (subclasses may override this hook).
     *
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    protected function resolveSchemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        return $this->schemaProps($request);
    }

    /**
     * Evaluate a boolean or Closure authorization condition against a request and optional model row.
     */
    protected function authorizeRowCallback(bool|Closure $condition, Request $request, mixed $row = null): bool
    {
        if (is_bool($condition)) {
            return $condition;
        }

        $reflection = new ReflectionFunction($condition);
        $params = $reflection->getParameters();

        if ($row === null) {
            if (count($params) <= 1) {
                return (bool) $condition($request);
            }

            return true;
        }

        if ($params === []) {
            return (bool) $condition();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), Model::class, true)) {
            return (bool) $condition($row, $request);
        }

        return (bool) $condition($request, $row);
    }

    public function modifyQuery(TableQueryContext $context): void {}

    public function isDatePaginated(): bool
    {
        return false;
    }

    public function defaultSortColumn(): ?string
    {
        return null;
    }

    public function defaultSortDirection(): string
    {
        return 'asc';
    }

    public function getDefaultDatePeriod(): string
    {
        return 'month';
    }

    public function undo(string $name, Closure $handler): static
    {
        $this->undoHandlers[$name] = $handler;

        return $this;
    }

    public function getUndoHandler(string $name): ?Closure
    {
        return $this->undoHandlers[$name] ?? null;
    }

    /**
     * Canonical semantic view type exposed to AI schema introspection.
     * Built-in values: table|kanban|calendar|timeline|gantt|tree|grid|list|split_inbox|map|custom
     */
    public function viewType(): string
    {
        return 'custom';
    }

    /**
     * Supported date-window granularities when isDatePaginated() is true.
     *
     * @return list<string>
     */
    public function supportedDatePeriods(): array
    {
        return $this->isDatePaginated() ? DateWindowResolver::PERIODS : [];
    }

    /**
     * Sanitized mode-specific metadata exposed inside AiTableSchema::$viewModes when FEAT-22 is enabled.
     *
     * @param  array{
     *     sensitive_keys: array<string, true>,
     *     sensitive_attributes: array<string, true>,
     *     excluded_columns: array<string, true>,
     *     hidden_columns?: array<string, true>,
     *     visible_columns: array<string, string>,
     * }  $sensitivityContext
     * @return array<string, mixed>
     */
    public function aiViewMetadata(
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        return [];
    }

    /**
     * Optional Laravel validation rules for runtime `view_options.<key>` parameters validated by TableRequestValidator.
     *
     * @return array<string, list<mixed>>
     */
    public function viewOptionValidationRules(TableBuilder $builder, Request $request): array
    {
        return [];
    }

    /**
     * Optional Draft 2020-12 JSON Schema property definitions for this mode's allowed `view_options`.
     *
     * @param  array{
     *     sensitive_keys: array<string, true>,
     *     sensitive_attributes: array<string, true>,
     *     excluded_columns: array<string, true>,
     *     hidden_columns?: array<string, true>,
     *     visible_columns: array<string, string>,
     * }  $sensitivityContext
     * @return array<string, array<string, mixed>>
     */
    public function aiViewOptionSchema(
        TableBuilder $builder,
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        return [];
    }

    /**
     * @param  array{
     *     sensitive_keys?: array<string, true>,
     *     sensitive_attributes?: array<string, true>,
     *     excluded_columns?: array<string, true>,
     *     hidden_columns?: array<string, true>,
     * }  $sensitivityContext
     */
    protected function isColumnSensitiveOrHidden(?string $column, array $sensitivityContext): bool
    {
        if ($column === null || $column === '') {
            return false;
        }

        if (isset($sensitivityContext['sensitive_keys'][$column])
            || isset($sensitivityContext['excluded_columns'][$column])
            || isset($sensitivityContext['hidden_columns'][$column])) {
            return true;
        }

        return TableQueryEngine::matchesSensitiveTarget($column, $sensitivityContext['sensitive_attributes'] ?? []);
    }

    /**
     * @return list<string>
     */
    protected function resolveSafeVisibleColumnKeys(TableBuilder $builder, Request $request): array
    {
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $keys = [];

        foreach ($builder->columns() as $column) {
            if (! $column->isVisible($request) || $column->getComponent() instanceof MaskedTextCell) {
                continue;
            }

            $key = $column->getKey();

            if (! isset($sensitiveKeys[$key])) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array{
     *     key: string,
     *     label: string,
     *     icon: string|null,
     *     component: string,
     *     default: bool,
     *     date_paginated: bool,
     *     props: array<string, mixed>,
     * }
     */
    public function toSchema(
        Request $request,
        bool $isDefault,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $resolvedLabel = $this->customLabel ?? $this->label();
        $resolvedIcon = $this->customIcon ?? $this->icon();
        $props = $this->resolveSchemaProps($request, $table, $config);

        return [
            'key' => $this->key(),
            'label' => is_string($resolvedLabel) ? $resolvedLabel : $this->key(),
            'icon' => is_string($resolvedIcon) ? $resolvedIcon : null,
            'component' => (string) $this->component(),
            'default' => $isDefault,
            'date_paginated' => $this->isDatePaginated(),
            'props' => $props,
        ];
    }

    /**
     * Resolve the active view mode from request or persisted state given authorized modes and tabs.
     *
     * @param  array<string, TableViewMode>  $modesByKey
     * @param  list<TableTab>  $authorizedTabs
     */
    public static function resolveActiveFromInput(
        array $modesByKey,
        array $authorizedTabs,
        mixed $requestedMode,
        mixed $requestedTab,
        string $defaultMode,
    ): ?self {
        if (is_string($requestedMode) && $requestedMode !== '' && isset($modesByKey[$requestedMode])) {
            return $modesByKey[$requestedMode];
        }

        $activeTab = null;

        if (is_string($requestedTab) && $requestedTab !== '') {
            foreach ($authorizedTabs as $candidate) {
                if ($candidate->getKey() === $requestedTab) {
                    $activeTab = $candidate;

                    break;
                }
            }
        }

        if ($activeTab === null) {
            foreach ($authorizedTabs as $candidate) {
                if ($candidate->isDefault()) {
                    $activeTab = $candidate;

                    break;
                }
            }
        }

        $tabMode = $activeTab?->getViewMode();

        if ($tabMode !== null && isset($modesByKey[$tabMode])) {
            return $modesByKey[$tabMode];
        }

        return $modesByKey[$defaultMode] ?? null;
    }

    /**
     * @return array{
     *     allowed: list<string>,
     *     default: string,
     *     date_paginated: array<string, bool>,
     *     modes: array<string, TableViewMode>,
     * }
     */
    public static function resolveModeConfig(TableBuilder $builder, Request $request): array
    {
        $declared = $builder->viewModes();

        if ($declared === []) {
            return ['allowed' => ['table'], 'default' => 'table', 'date_paginated' => [], 'modes' => []];
        }

        $authorized = array_values(array_filter(
            $declared,
            static fn (TableViewMode $mode): bool => $mode->isAuthorized($request),
        ));

        if ($authorized === []) {
            return ['allowed' => ['table'], 'default' => 'table', 'date_paginated' => [], 'modes' => []];
        }

        $allowed = [];
        $default = $authorized[0]->key();
        $datePaginated = [];
        $modes = [];

        foreach ($authorized as $mode) {
            $key = $mode->key();
            $allowed[] = $key;
            $datePaginated[$key] = $mode->isDatePaginated();
            $modes[$key] ??= $mode;

            if ($mode->isDefault()) {
                $default = $key;
            }
        }

        return [
            'allowed' => array_values(array_unique($allowed)),
            'default' => $default,
            'date_paginated' => $datePaginated,
            'modes' => $modes,
        ];
    }

    /**
     * @return array{options: list<int>, default: int}
     */
    public static function resolvePerPageConfig(TableConfig $config, ?self $targetMode): array
    {
        if (! $targetMode instanceof GridView) {
            return [
                'options' => $config->getPerPageOptions(),
                'default' => $config->getDefaultPerPage(),
            ];
        }

        return [
            'options' => $targetMode->getAllowedPerPageOptions($config),
            'default' => $targetMode->getDefaultPerPage($config),
        ];
    }

    public static function resolveActiveForBuilder(
        TableBuilder $builder,
        Request $request,
        mixed $requestedMode = null,
        mixed $requestedTab = null,
    ): ?self {
        $modeConfig = self::resolveModeConfig($builder, $request);

        if ($modeConfig['modes'] === []) {
            return null;
        }

        $authorizedTabs = array_values(array_filter(
            $builder->tabs(),
            static fn (TableTab $tab): bool => $tab->isAuthorized($request),
        ));

        return self::resolveActiveFromInput(
            $modeConfig['modes'],
            $authorizedTabs,
            $requestedMode,
            $requestedTab,
            $modeConfig['default'],
        );
    }

    /**
     * @return list<int>
     */
    public static function resolveAllowedPerPageOptions(
        TableBuilder $builder,
        TableConfig $config,
        Request $request,
        mixed $requestedMode = null,
        mixed $requestedTab = null,
    ): array {
        $targetMode = self::resolveActiveForBuilder($builder, $request, $requestedMode, $requestedTab);

        return self::resolvePerPageConfig($config, $targetMode)['options'];
    }
}
