<?php

declare(strict_types=1);

namespace Tabula\Columns;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Throwable;

/**
 * Introspects an Eloquent model's schema and $casts (excluding $hidden) to scaffold starter Column definitions.
 */
final class AutoColumns
{
    /** @var list<string> */
    private array $exceptColumns = [];

    /** @var list<string>|null */
    private ?array $onlyColumns = null;

    /** @var list<string>|bool */
    private array|bool $sortableColumns = false;

    /** @var list<string>|bool */
    private array|bool $searchableColumns = false;

    /** @var array<string, Closure|Column<Model>> */
    private array $overrides = [];

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function __construct(
        private readonly string $modelClass,
    ) {
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException("AutoColumns::from() requires a valid Eloquent Model class [{$modelClass}].");
        }
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public static function from(string $modelClass): self
    {
        return new self($modelClass);
    }

    /**
     * @param  list<string>|string  $columns
     */
    public function except(array|string $columns): self
    {
        $items = is_array($columns) ? $columns : [$columns];
        $this->exceptColumns = array_values(array_unique(array_merge($this->exceptColumns, $items)));

        return $this;
    }

    /**
     * @param  list<string>|string  $columns
     */
    public function only(array|string $columns): self
    {
        $this->onlyColumns = array_values(is_array($columns) ? $columns : [$columns]);

        return $this;
    }

    /**
     * @param  list<string>|bool  $columns
     */
    public function sortable(array|bool $columns = true): self
    {
        $this->sortableColumns = is_array($columns) ? array_values($columns) : $columns;

        return $this;
    }

    /**
     * @param  list<string>|bool  $columns
     */
    public function searchable(array|bool $columns = true): self
    {
        $this->searchableColumns = is_array($columns) ? array_values($columns) : $columns;

        return $this;
    }

    /**
     * @param  Closure(): Column<Model>|Column<Model>  $factory
     */
    public function override(string $column, Closure|Column $factory): self
    {
        $this->overrides[$column] = $factory;

        return $this;
    }

    /**
     * @return list<Column<Model>>
     */
    public function toArray(): array
    {
        /** @var Model $model */
        $model = new $this->modelClass;
        $hidden = $model->getHidden();
        $casts = $model->getCasts();
        $schemaTypes = $this->introspectSchemaTypes($model);

        $attributes = $schemaTypes !== []
            ? array_keys($schemaTypes)
            : array_values(array_unique(array_filter(array_merge(
                [$model->getKeyName()],
                $model->getFillable(),
                array_keys($casts),
            ))));

        if ($this->onlyColumns !== null) {
            $attributes = array_values(array_intersect($this->onlyColumns, $attributes));
        }

        $columns = [];

        foreach ($attributes as $attribute) {
            if (in_array($attribute, $hidden, true)) {
                continue;
            }

            if (in_array($attribute, $this->exceptColumns, true)) {
                continue;
            }

            if (isset($this->overrides[$attribute])) {
                $override = $this->overrides[$attribute];
                $column = $override instanceof Closure ? $override() : $override;
            } else {
                $column = $this->buildColumnForAttribute(
                    $attribute,
                    $casts[$attribute] ?? null,
                    $schemaTypes[$attribute] ?? null,
                );
            }

            if (! $column instanceof Column) {
                continue;
            }

            if ($this->shouldMarkSortable($attribute)) {
                $column->sortable();
            }

            if ($this->shouldMarkSearchable($attribute)) {
                $column->searchable();
            }

            $columns[] = $column;
        }

        return $columns;
    }

    /**
     * @return array<string, string>
     */
    private function introspectSchemaTypes(Model $model): array
    {
        try {
            $schema = $model->getConnection()->getSchemaBuilder();
            $table = $model->getTable();
            $types = [];

            if (method_exists($schema, 'getColumns')) {
                foreach ($schema->getColumns($table) as $col) {
                    if (is_array($col) && is_string($col['name'] ?? null)) {
                        $type = is_string($col['type'] ?? null) && $col['type'] !== ''
                            ? $col['type']
                            : (string) ($col['type_name'] ?? 'string');
                        $types[$col['name']] = strtolower($type);
                    }
                }

                if ($types !== []) {
                    return $types;
                }
            }

            foreach ($schema->getColumnListing($table) as $name) {
                $types[$name] = strtolower($schema->getColumnType($table, $name));
            }

            return $types;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return Column<Model>
     */
    private function buildColumnForAttribute(string $attribute, mixed $cast, ?string $schemaType): Column
    {
        if (is_string($cast) && $cast !== '') {
            if (enum_exists($cast) && is_subclass_of($cast, BackedEnum::class)) {
                return EnumColumn::make($attribute)->enum($cast);
            }

            $baseCast = strtolower(explode(':', $cast)[0]);

            if (in_array($baseCast, ['bool', 'boolean'], true)) {
                return BooleanColumn::make($attribute);
            }

            if (in_array($baseCast, ['date', 'datetime', 'immutable_date', 'immutable_datetime', 'timestamp'], true)) {
                return DateColumn::make($attribute);
            }

            if (in_array($baseCast, ['int', 'integer', 'float', 'double', 'real', 'decimal'], true)) {
                return NumberColumn::make($attribute);
            }

            if ($baseCast === 'string') {
                return TextColumn::make($attribute);
            }
        }

        if ($schemaType !== null) {
            if ($schemaType === 'tinyint(1)' || str_contains($schemaType, 'bool')) {
                return BooleanColumn::make($attribute);
            }

            if (str_contains($schemaType, 'date') || str_contains($schemaType, 'time')) {
                return DateColumn::make($attribute);
            }

            if (preg_match('/\b(int|integer|bigint|smallint|mediumint|tinyint|float|double|real|decimal|numeric)\b/', $schemaType) === 1) {
                return NumberColumn::make($attribute);
            }
        }

        return TextColumn::make($attribute);
    }

    private function shouldMarkSortable(string $attribute): bool
    {
        if ($this->sortableColumns === true) {
            return true;
        }

        return is_array($this->sortableColumns) && in_array($attribute, $this->sortableColumns, true);
    }

    private function shouldMarkSearchable(string $attribute): bool
    {
        if ($this->searchableColumns === true) {
            return true;
        }

        return is_array($this->searchableColumns) && in_array($attribute, $this->searchableColumns, true);
    }
}
