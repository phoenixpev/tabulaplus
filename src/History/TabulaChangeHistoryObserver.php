<?php

declare(strict_types=1);

namespace Tabula\History;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\History\DTO\FieldChange;
use Tabula\Routing\TableRouteRegistry;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Optional Eloquent observer recording out-of-band model changes while skipping Tabula write-path duplicates.
 */
final class TabulaChangeHistoryObserver
{
    public function created(Model $model): void
    {
        $this->recordModelEvent($model, 'eloquent_created', isCreate: true);
    }

    public function updated(Model $model): void
    {
        $this->recordModelEvent($model, 'eloquent_updated', isCreate: false);
    }

    public function restored(Model $model): void
    {
        $this->recordModelEvent($model, 'eloquent_restored', isCreate: false);
    }

    private function recordModelEvent(Model $model, string $event, bool $isCreate): void
    {
        $request = $this->resolveCurrentRequest();

        if (ChangeHistoryContext::isObserverSuppressed($request)) {
            return;
        }

        $container = Container::getInstance();
        $manager = $container->bound(ChangeHistoryManager::class)
            ? $container->make(ChangeHistoryManager::class)
            : new ChangeHistoryManager;

        [$tableName, $historyConfig, $table, $tableConfig] = $this->resolveConfigForModel($model, $manager);

        if (! $historyConfig->isEnabled()) {
            return;
        }

        $driverName = $manager->resolveEffectiveDriverName($historyConfig);

        if ($driverName === 'null' && ! $manager->hasFake()) {
            return;
        }

        $driver = $manager->driver($historyConfig->getDriver());

        if (! $driver->supportsRecording()) {
            return;
        }

        $excluded = array_values(array_unique(array_merge(
            ChangeHistoryRecorder::defaultExcludedAttributes(),
            $historyConfig->getExcludedColumns(),
            $this->readModelListProperty($model, 'tabulaHistoryExclude'),
            [$model->getKeyName()],
        )));

        $redactedList = array_values(array_unique(array_merge(
            $historyConfig->getRedactedColumns(),
            $this->readModelListProperty($model, 'tabulaHistoryRedact'),
        )));

        $modelOnly = $this->readModelListProperty($model, 'tabulaHistoryOnly');
        $onlyList = $modelOnly !== [] ? $modelOnly : $historyConfig->getOnlyColumns();

        /** @var array<string, Column<mixed>> $columnsByField */
        $columnsByField = [];
        /** @var list<string>|null $allowedAttributes */
        $allowedAttributes = null;

        if ($table instanceof AbstractTable && $tableConfig instanceof TableConfig) {
            $builder = TableBuilder::resolve($table, $tableConfig, $request ?? Request::create('/'));
            $allowedAttributes = [];

            foreach ($builder->columns() as $column) {
                if ($column instanceof ComputedColumn || $column->isRelationAggregate()) {
                    continue;
                }

                $attr = $column->getAttribute();

                if ($column->isSensitive()) {
                    $redactedList[] = $column->getKey();
                    $redactedList[] = $attr;

                    if ($column->hasJsonPath() && str_contains($attr, '->')) {
                        $redactedList[] = explode('->', $attr, 2)[0];
                    }
                }

                if (! $column->hasJsonPath() && ! str_contains($attr, '.')) {
                    $columnsByField[$attr] ??= $column;
                    $allowedAttributes[] = $attr;
                }
            }

            $allowedAttributes = array_values(array_unique(array_merge(
                $allowedAttributes,
                $historyConfig->getIncludedUnmappedAttributes(),
            )));
            $redactedList = array_values(array_unique($redactedList));
        }

        $recorder = ChangeHistoryRecorder::resolveInstance();
        $changes = [];

        if ($isCreate) {
            foreach ($model->getAttributes() as $field => $_) {
                $field = (string) $field;
                $column = $columnsByField[$field] ?? null;

                if (! $this->shouldTrackField($field, $column, $allowedAttributes, $excluded, $onlyList)) {
                    continue;
                }

                $newVal = $model->getAttribute($field);

                if ($newVal === null) {
                    continue;
                }

                $change = $recorder->buildFieldChange(
                    field: $field,
                    column: $column,
                    oldValue: null,
                    newValue: $newVal,
                    historyConfig: $historyConfig,
                    forceSensitive: $this->isRedactedField($field, $column, $redactedList),
                );

                if ($change !== null) {
                    $changes[] = $change;
                }
            }
        } else {
            $dirty = $model->getChanges();
            $previous = method_exists($model, 'getPrevious') ? $model->getPrevious() : [];
            $prevModel = null;

            if ($previous !== []) {
                // Hydrate raw previous DB values on a non-persisted clone so casts match $model->getAttribute().
                $prevModel = $model->newInstance();
                $prevModel->setRawAttributes($previous, true);
            }

            foreach ($dirty as $field => $_) {
                $field = (string) $field;
                $column = $columnsByField[$field] ?? null;

                if (! $this->shouldTrackField($field, $column, $allowedAttributes, $excluded, $onlyList)) {
                    continue;
                }

                $oldVal = array_key_exists($field, $previous)
                    ? ($prevModel !== null && $model->hasCast($field) ? $prevModel->getAttribute($field) : $previous[$field])
                    : $model->getOriginal($field);
                $newVal = $model->getAttribute($field);

                if (ChangeHistoryRecorder::valuesEqual($oldVal, $newVal)) {
                    continue;
                }

                $change = $recorder->buildFieldChange(
                    field: $field,
                    column: $column,
                    oldValue: $oldVal,
                    newValue: $newVal,
                    historyConfig: $historyConfig,
                    forceSensitive: $this->isRedactedField($field, $column, $redactedList),
                );

                if ($change instanceof FieldChange) {
                    $changes[] = $change;
                }
            }

            if ($changes === [] && $event === 'eloquent_updated') {
                return;
            }
        }

        $recorder->recordDirectChanges(
            tableName: $tableName,
            model: $model,
            event: $event,
            changes: $changes,
            request: $request,
            historyConfig: $historyConfig,
        );
    }

    /**
     * @param  list<string>|null  $allowedAttributes
     * @param  list<string>  $excluded
     * @param  list<string>|null  $onlyList
     */
    private function shouldTrackField(
        string $field,
        ?Column $column,
        ?array $allowedAttributes,
        array $excluded,
        ?array $onlyList,
    ): bool {
        if ($allowedAttributes !== null && ! in_array($field, $allowedAttributes, true)) {
            return false;
        }

        if (in_array($field, $excluded, true) || ($column !== null && in_array($column->getKey(), $excluded, true))) {
            return false;
        }

        if ($onlyList !== null && ! in_array($field, $onlyList, true) && ($column === null || ! in_array($column->getKey(), $onlyList, true))) {
            return false;
        }

        return true;
    }

    /**
     * @param  list<string>  $redactedList
     */
    private function isRedactedField(string $field, ?Column $column, array $redactedList): bool
    {
        return in_array($field, $redactedList, true)
            || ($column !== null && in_array($column->getKey(), $redactedList, true));
    }

    /**
     * @return array{0: string, 1: ChangeHistoryConfig, 2: ?AbstractTable<mixed>, 3: ?TableConfig}
     */
    private function resolveConfigForModel(Model $model, ChangeHistoryManager $manager): array
    {
        $explicitTable = property_exists($model, 'tabulaHistoryTable') && is_string($model->tabulaHistoryTable)
            ? $model->tabulaHistoryTable
            : '*';

        $container = Container::getInstance();

        if ($container->bound(TableRouteRegistry::class)) {
            /** @var TableRouteRegistry $registry */
            $registry = $container->make(TableRouteRegistry::class);

            foreach ($registry->allTableClasses() as $tableClass) {
                try {
                    /** @var AbstractTable<mixed> $table */
                    $table = $container->make($tableClass);

                    if ($explicitTable !== '*' && $table->name() !== $explicitTable) {
                        continue;
                    }

                    if ($table->query()->getModel()::class === $model::class) {
                        $tableConfig = $table->resolveConfig();
                        $hc = $tableConfig->getChangeHistoryConfig();

                        if ($hc !== null) {
                            return [$table->name(), $hc, $table, $tableConfig];
                        }

                        if ($tableConfig->isChangeHistoryExplicitlyDisabled()) {
                            return [$table->name(), ChangeHistoryConfig::make()->enabled(false), $table, $tableConfig];
                        }
                    }
                } catch (\Throwable) {
                    continue;
                }
            }
        }

        $fallback = ChangeHistoryConfig::fromContainerConfig()
            ->enabled(ContainerConfig::bool('tabula.change_history.enabled', false) || $manager->hasFake());

        return [$explicitTable, $fallback, null, null];
    }

    /**
     * @return list<string>
     */
    private function readModelListProperty(Model $model, string $property): array
    {
        if (! property_exists($model, $property) || ! is_array($model->{$property})) {
            return [];
        }

        return array_values(array_filter(array_map('strval', $model->{$property}), static fn (string $v): bool => $v !== ''));
    }

    private function resolveCurrentRequest(): ?Request
    {
        $active = ChangeHistoryContext::activeRequest();

        if ($active !== null) {
            return $active;
        }

        $container = Container::getInstance();

        if ($container->bound('request')) {
            $req = $container->make('request');

            return $req instanceof Request ? $req : null;
        }

        return null;
    }
}
