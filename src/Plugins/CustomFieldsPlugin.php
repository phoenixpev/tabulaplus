<?php

declare(strict_types=1);

namespace Tabula\Plugins;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Columns\BadgeColumn;
use Tabula\Columns\BooleanColumn;
use Tabula\Columns\Column;
use Tabula\Columns\ColumnGroup;
use Tabula\Columns\DateColumn;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Columns\TextColumn;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\EditableDateCell;
use Tabula\Components\Cells\EditableMoneyCell;
use Tabula\Components\Cells\EditableNumberCell;
use Tabula\Components\Cells\EditableTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\ToggleCell;
use Tabula\Contracts\CustomFieldProvider;
use Tabula\Contracts\TablePlugin;
use Tabula\CustomFields\CustomFieldDefinition;
use Tabula\CustomFields\CustomFieldRuleSanitizer;
use Tabula\CustomFields\CustomFieldsConfig;
use Tabula\CustomFields\CustomFieldStorage;
use Tabula\CustomFields\DatabaseCustomFieldProvider;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Enums\CustomFieldType;
use Tabula\Enums\DatePreset;
use Tabula\Filters\BooleanFilter;
use Tabula\Filters\CallbackFilter;
use Tabula\Filters\DateRangeFilter;
use Tabula\Filters\Filter;
use Tabula\Filters\MultiSelectFilter;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Filters\SelectFilter;
use Tabula\Imports\ImportColumn;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\TableQueryContext;
use Tabula\Support\ContainerConfig;
use Tabula\Support\Iso4217;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Throwable;
use WeakMap;

/**
 * Registers tenant custom fields onto columns, filters, search targets, exports, and imports.
 */
final class CustomFieldsPlugin implements TablePlugin
{
    public readonly CustomFieldsConfig $config;

    /** @var WeakMap<Model, array<string, array{sig: string, map: array<string, mixed>}>>|null */
    private static ?WeakMap $eavRowCache = null;

    /**
     * @param  class-string<CustomFieldProvider>|CustomFieldProvider|null  $provider
     */
    public function __construct(
        string|CustomFieldProvider|null $provider = null,
        ?CustomFieldsConfig $config = null,
    ) {
        $resolved = $config ?? CustomFieldsConfig::make();

        if ($provider !== null) {
            $resolved->provider($provider);
        }

        $this->config = $resolved;
    }

    public static function configure(Closure $callback): self
    {
        $config = CustomFieldsConfig::make();
        $callback($config);

        return new self(null, $config);
    }

    public static function flushRequestCache(): void
    {
        self::$eavRowCache = null;
    }

    public function apply(TableBuilder $builder, AbstractTable $table, Request $request): void
    {
        $provider = $this->resolveProvider();

        if ($provider === null) {
            return;
        }

        $tenantToken = $this->resolveTenantToken($request, $provider);

        if ($tenantToken !== null) {
            $builder->addTenantScopeToken('custom_fields', $tenantToken);
        }

        $builder->addSchemaFingerprintPart('custom_fields', $provider->fingerprintFor($table, $request));

        $definitions = $provider->fieldsFor($table, $request);

        if ($definitions === []) {
            return;
        }

        $maxFields = $this->config->getMaxFields();

        if (count($definitions) > $maxFields) {
            usort($definitions, static function (CustomFieldDefinition $a, CustomFieldDefinition $b): int {
                $posCmp = $a->position <=> $b->position;

                return $posCmp !== 0 ? $posCmp : strcmp($a->key, $b->key);
            });
            $definitions = array_slice($definitions, 0, $maxFields);
            $this->logWarning('Tabula custom fields exceeded limit and were truncated.', [
                'table' => $table->name(),
                'limit' => $maxFields,
            ]);
        } else {
            usort($definitions, static fn (CustomFieldDefinition $a, CustomFieldDefinition $b): int => $a->position <=> $b->position);
        }

        $rootModel = $this->resolveRootModel($table);
        $hasImportConfig = $this->config->shouldIncludeInImports() && $table->import() !== null;
        $maxOptions = ContainerConfig::int('tabula.custom_fields.max_options_per_field', 200, 1);

        /** @var list<Column<mixed>> $registeredColumns */
        $registeredColumns = [];

        foreach ($definitions as $def) {
            if (! $this->isValidIdentifier($def->key, 64)) {
                $this->logWarning('Tabula custom field skipped due to unsafe key.', [
                    'table' => $table->name(),
                    'key' => $def->key,
                ]);

                continue;
            }

            $columnKey = $this->resolveColumnKey($def->key);

            if (! $this->isValidIdentifier($columnKey, 64)) {
                $this->logWarning('Tabula custom field skipped due to invalid prefixed key.', [
                    'table' => $table->name(),
                    'key' => $columnKey,
                ]);

                continue;
            }

            if ($builder->hasStaticColumn($columnKey) || $builder->hasColumn($columnKey)) {
                $this->logWarning('Tabula custom field key collided with an existing column and was skipped.', [
                    'table' => $table->name(),
                    'key' => $columnKey,
                ]);

                continue;
            }

            if (! $this->isAllowedStorage($def, $rootModel, $table->name())) {
                continue;
            }

            $optionMeta = $this->normalizeOptions($def->options, $maxOptions);
            $rules = CustomFieldRuleSanitizer::sanitize($def->validationRules, $def->trustedRules, $columnKey);

            if ($def->required && ! in_array('required', $rules, true)) {
                $rules = ['required', ...array_values(array_filter($rules, static fn (mixed $r): bool => $r !== 'nullable'))];
            }

            $column = $this->buildColumn($def, $columnKey, $optionMeta, $rules);
            $this->wireColumnStorage($column, $def, $columnKey, $builder);

            $registeredColumns[] = $column;

            if ($def->filterable) {
                $builder->addFilter($this->buildFilter($def, $columnKey, $optionMeta['options']));
            }

            if ($hasImportConfig && $def->importable) {
                [$importCol, $afterHook] = $this->buildImport($def, $columnKey, $optionMeta['keys'], $rules);
                $builder->addImportColumn($importCol, $afterHook);
            }
        }

        if ($registeredColumns === []) {
            return;
        }

        $groupLabel = $this->config->getColumnGroupLabel();

        if ($groupLabel !== null) {
            $groupKey = $this->config->getColumnGroupKey() ?? (Str::slug($groupLabel, '_') ?: 'custom_fields');
            $builder->addColumnGroup(ColumnGroup::make($groupKey, $groupLabel, $registeredColumns));
        } else {
            $builder->addColumns($registeredColumns);
        }
    }

    public function resolveProvider(): ?CustomFieldProvider
    {
        $provider = $this->config->getProvider();

        if ($provider === null) {
            return null;
        }

        if (is_string($provider)) {
            $resolved = Container::getInstance()->make($provider);

            if (! $resolved instanceof CustomFieldProvider) {
                throw new InvalidArgumentException("Custom field provider [{$provider}] must implement ".CustomFieldProvider::class.'.');
            }

            $provider = $resolved;
        }

        if ($provider instanceof DatabaseCustomFieldProvider) {
            return $provider->withScoping(
                $this->config->getTenantResolver(),
                $this->config->requiresTenantScope(),
                $this->config->hasExplicitRequireTenantScope(),
            );
        }

        return $provider;
    }

    private function resolveColumnKey(string $rawKey): string
    {
        $prefix = $this->config->getKeyPrefix();

        if ($prefix === '' || str_starts_with($rawKey, $prefix)) {
            return $rawKey;
        }

        return $prefix.$rawKey;
    }

    private function isValidIdentifier(string $key, int $maxLen): bool
    {
        return strlen($key) <= $maxLen && preg_match('/^[a-z][a-z0-9_]*$/', $key) === 1;
    }

    private function isAllowedStorage(CustomFieldDefinition $def, ?Model $rootModel, string $tableName): bool
    {
        if ($def->storage->mode === CustomFieldStorage::MODE_JSON) {
            $baseColumn = $def->storage->jsonColumn;
            $jsonPath = $def->storage->toJsonPath();

            if ($baseColumn === null || $jsonPath === null || ! in_array($baseColumn, $this->config->getAllowedJsonColumns(), true)) {
                $this->logWarning('Tabula custom field skipped: JSON base column is outside allowedJsonColumns.', [
                    'table' => $tableName,
                    'key' => $def->key,
                    'column' => $baseColumn,
                ]);

                return false;
            }

            return true;
        }

        if ($def->storage->mode === CustomFieldStorage::MODE_EAV) {
            $relation = $def->storage->eavRelation;

            if ($relation === null || ! in_array($relation, $this->config->getAllowedEavRelations(), true)) {
                $this->logWarning('Tabula custom field skipped: EAV relation is outside allowedEavRelations.', [
                    'table' => $tableName,
                    'key' => $def->key,
                    'relation' => $relation,
                ]);

                return false;
            }

            if (! $rootModel instanceof Model || ! Column::isSafeRelationMethod($rootModel, $relation)) {
                $this->logWarning('Tabula custom field skipped: EAV relation is not a safe Eloquent relation on model.', [
                    'table' => $tableName,
                    'key' => $def->key,
                    'relation' => $relation,
                ]);

                return false;
            }

            try {
                $relObj = Relation::noConstraints(static fn (): mixed => $rootModel->{$relation}());
            } catch (Throwable) {
                $relObj = null;
            }

            if (! ($relObj instanceof HasMany || $relObj instanceof MorphMany)) {
                $this->logWarning('Tabula custom field skipped: EAV relation must be HasMany or MorphMany.', [
                    'table' => $tableName,
                    'key' => $def->key,
                    'relation' => $relation,
                ]);

                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>|list<array<string, mixed>>  $rawOptions
     * @return array{
     *     options: list<array{value: string, label: string, tone?: string}>,
     *     labels: array<string, string>,
     *     colors: array<string, string>,
     *     keys: list<string>,
     * }
     */
    private function normalizeOptions(array $rawOptions, int $maxOptions): array
    {
        $options = [];
        $labels = [];
        $colors = [];
        $keys = [];
        $count = 0;

        foreach ($rawOptions as $k => $entry) {
            if ($count >= $maxOptions) {
                break;
            }

            if (is_array($entry) && array_key_exists('value', $entry)) {
                $value = ScalarNormalizer::toString($entry['value']);
                $label = array_key_exists('label', $entry) ? ScalarNormalizer::toString($entry['label']) : $value;
                $item = ['value' => $value, 'label' => $label];

                if (isset($entry['tone']) && is_string($entry['tone']) && $entry['tone'] !== '') {
                    $item['tone'] = $entry['tone'];
                    $colors[$value] = $entry['tone'];
                }

                $options[] = $item;
                $labels[$value] = $label;
                $keys[] = $value;
                $count++;

                continue;
            }

            $value = (string) $k;
            $label = ScalarNormalizer::toString($entry);
            $options[] = ['value' => $value, 'label' => $label];
            $labels[$value] = $label;
            $keys[] = $value;
            $count++;
        }

        return [
            'options' => $options,
            'labels' => $labels,
            'colors' => $colors,
            'keys' => array_values(array_unique($keys)),
        ];
    }

    /**
     * @param  array{
     *     options: list<array{value: string, label: string, tone?: string}>,
     *     labels: array<string, string>,
     *     colors: array<string, string>,
     *     keys: list<string>,
     * }  $optionMeta
     * @param  list<mixed>  $rules
     * @return Column<mixed>
     */
    private function buildColumn(CustomFieldDefinition $def, string $columnKey, array $optionMeta, array $rules): Column
    {
        $currency = $def->currency ?? 'USD';
        $dateFormat = $def->dateFormat ?? 'date';

        /** @var Column<mixed> $column */
        $column = match ($def->type) {
            CustomFieldType::Text => TextColumn::make($columnKey, $def->label),
            CustomFieldType::Number => NumberColumn::make($columnKey, $def->label)->decimals($def->decimals),
            CustomFieldType::Money => MoneyColumn::make($columnKey, $def->label)
                ->currency($currency)
                ->decimals($def->decimals)
                ->inCents($def->minorUnits),
            CustomFieldType::Boolean => BooleanColumn::make($columnKey, $def->label),
            CustomFieldType::Date => DateColumn::make($columnKey, $def->label)->format($dateFormat),
            CustomFieldType::Select => BadgeColumn::make($columnKey, $def->label)
                ->labels($optionMeta['labels'])
                ->colors($optionMeta['colors']),
            CustomFieldType::MultiSelect => Column::make($columnKey, $def->label)
                ->component(
                    TagListCell::make()
                        ->labels($optionMeta['labels'])
                        ->colors($optionMeta['colors']),
                ),
        };

        if ($def->editable) {
            $cell = $this->buildEditableCell($def, $optionMeta, $rules, $currency, $dateFormat);
            $column->component($cell);
        }

        $column->dynamic();
        $column->meta([
            ...$def->meta,
            'origin' => 'custom_field',
            'custom_field_type' => $def->type->value,
            'custom_field_storage' => $def->storage->mode,
        ]);

        if ($def->hiddenByDefault) {
            $column->hiddenByDefault();
        }

        if ($def->description !== null) {
            $column->description($def->description);
        }

        if ($def->unit !== null) {
            $column->unit($def->unit);
        }

        $column->exportable($this->config->shouldIncludeInExports() && $def->exportable);

        return $column;
    }

    /**
     * @param  array{
     *     options: list<array{value: string, label: string, tone?: string}>,
     *     labels: array<string, string>,
     *     colors: array<string, string>,
     *     keys: list<string>,
     * }  $optionMeta
     * @param  list<mixed>  $rules
     * @return CellComponent<mixed>
     */
    private function buildEditableCell(
        CustomFieldDefinition $def,
        array $optionMeta,
        array $rules,
        string $currency,
        string $dateFormat,
    ): CellComponent {
        /** @var EditableTextCell|EditableNumberCell|EditableMoneyCell|ToggleCell|EditableDateCell|SelectCell $cell */
        $cell = match ($def->type) {
            CustomFieldType::Text => EditableTextCell::make()->nullable(! $def->required),
            CustomFieldType::Number => EditableNumberCell::make()->decimals($def->decimals)->nullable(! $def->required),
            CustomFieldType::Money => EditableMoneyCell::make()
                ->currency($currency)
                ->decimals($def->decimals)
                ->inCents($def->minorUnits)
                ->nullable(! $def->required)
                ->allowNegative(self::rulesAllowNegative($rules)),
            CustomFieldType::Boolean => ToggleCell::make(),
            CustomFieldType::Date => EditableDateCell::make()->format($dateFormat)->nullable(! $def->required),
            CustomFieldType::Select => SelectCell::make()
                ->options($optionMeta['options'])
                ->labels($optionMeta['labels'])
                ->colors($optionMeta['colors'])
                ->nullable(! $def->required),
            CustomFieldType::MultiSelect => SelectCell::make()
                ->multiple()
                ->options($optionMeta['options'])
                ->labels($optionMeta['labels'])
                ->colors($optionMeta['colors'])
                ->nullable(! $def->required),
        };

        if ($rules !== []) {
            $cell->rules($rules);
        }

        if ($this->config->hasExplicitAuthorizeEdit()) {
            $config = $this->config;
            $cell->authorize(static fn (Request $request, mixed $row): bool => $config->canEdit($request, $row, $def));
        }

        if ($def->storage->mode === CustomFieldStorage::MODE_EAV && $def->storage->eavRelation !== null) {
            $eavRelation = $def->storage->eavRelation;
            $cell->saveUsing(static function (mixed $row, mixed $value) use ($eavRelation, $def): void {
                if (! $row instanceof Model) {
                    return;
                }

                $encoded = self::encodeEavValue($value, $def);
                DB::transaction(static function () use ($row, $eavRelation, $def, $encoded): void {
                    self::upsertEavValue($row, $eavRelation, $def, $encoded);
                });
            });
        }

        return $cell;
    }

    /**
     * @param  Column<mixed>  $column
     */
    private function wireColumnStorage(
        Column $column,
        CustomFieldDefinition $def,
        string $columnKey,
        TableBuilder $builder,
    ): void {
        $isSearchable = $this->config->shouldIncludeInSearch() && $def->searchable;

        if ($def->storage->mode === CustomFieldStorage::MODE_JSON) {
            $jsonPath = $def->storage->toJsonPath();

            if ($jsonPath !== null) {
                $column->jsonPath($jsonPath);
            }

            if ($def->sortable) {
                $column->sortable(true);
            }

            if ($isSearchable) {
                $column->searchable(true);
                $builder->addSearchColumn($columnKey);
            }

            return;
        }

        $eavRelation = $def->storage->eavRelation;

        if ($eavRelation === null) {
            return;
        }

        $eavLookupKey = self::resolveEavLookupKey($def);
        $keyColumn = $def->storage->eavKeyColumn;
        $valueColumn = $def->storage->eavValueColumn;

        $column->with($eavRelation);
        $column->value(static function (mixed $row) use ($eavRelation, $eavLookupKey, $keyColumn, $valueColumn, $def): mixed {
            $map = self::extractEavMap($row, $eavRelation, $keyColumn, $valueColumn);
            $raw = $map[$eavLookupKey] ?? null;

            return self::decodeEavValue($raw, $def);
        });

        if ($def->sortable) {
            $column->sortable(static function (Builder $query, string $direction) use ($column, $eavRelation, $eavLookupKey, $keyColumn, $valueColumn, $def): void {
                $model = $query->getModel();
                $rel = Relation::noConstraints(static fn (): mixed => $model->{$eavRelation}());

                if (! ($rel instanceof HasMany || $rel instanceof MorphMany)) {
                    return;
                }

                $grammar = $query->getQuery()->getGrammar();
                $relatedTable = $grammar->wrapTable($rel->getRelated()->getTable());
                $relatedFk = $grammar->wrap($rel->getQualifiedForeignKeyName());
                $parentPk = $grammar->wrap($rel->getQualifiedParentKeyName());
                $qualifiedKeyCol = $grammar->wrap($rel->getRelated()->qualifyColumn($keyColumn));
                $qualifiedValCol = $grammar->wrap($rel->getRelated()->qualifyColumn($valueColumn));

                $bindings = [$eavLookupKey];
                $morphSql = '';

                if ($rel instanceof MorphMany) {
                    $morphType = $grammar->wrap($rel->getQualifiedMorphType());
                    $morphSql = " AND {$morphType} = ?";
                    $bindings[] = $rel->getMorphClass();
                }

                $driver = $query->getConnection()->getDriverName();
                $castExpr = self::eavNumericOrScalarExpression($qualifiedValCol, $driver, $def->type);
                $subSql = "(SELECT {$castExpr} FROM {$relatedTable} WHERE {$relatedFk} = {$parentPk} AND {$qualifiedKeyCol} = ?{$morphSql} LIMIT 1)";

                SqlQueryHelpers::applyPortableRawNullsSort($query, $subSql, $direction, $column->getNullsPosition(), $bindings);
            });
        }

        if ($isSearchable) {
            $column->searchable(static function (Builder $query, string $term) use ($eavRelation, $eavLookupKey, $keyColumn, $valueColumn): void {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);

                $query->whereHas($eavRelation, static function (Builder $sub) use ($eavLookupKey, $keyColumn, $valueColumn, $escaped): void {
                    $qualifiedKey = $sub->getModel()->qualifyColumn($keyColumn);
                    $qualifiedVal = $sub->getModel()->qualifyColumn($valueColumn);
                    $sub->where($qualifiedKey, '=', $eavLookupKey);
                    self::applySubqueryLikeMatch($sub, $qualifiedVal, "%{$escaped}%");
                });
            });
            $builder->addSearchColumn($columnKey);
        }
    }

    /**
     * @param  list<array{value: string, label: string, tone?: string}>  $options
     * @return Filter<Model>
     */
    private function buildFilter(CustomFieldDefinition $def, string $columnKey, array $options): Filter
    {
        if ($def->storage->mode === CustomFieldStorage::MODE_JSON) {
            return $this->buildJsonFilter($def, $columnKey, $options);
        }

        return $this->buildEavFilter($def, $columnKey, $options);
    }

    /**
     * @param  list<array{value: string, label: string, tone?: string}>  $options
     * @return Filter<Model>
     */
    private function buildJsonFilter(CustomFieldDefinition $def, string $columnKey, array $options): Filter
    {
        $jsonPath = (string) $def->storage->toJsonPath();

        if ($def->type === CustomFieldType::Text) {
            return CallbackFilter::make($columnKey, $def->label)
                ->inputType('text')
                ->jsonPath($jsonPath)
                ->query(static function (Builder|QueryBuilder $query, mixed $value) use ($jsonPath): void {
                    if (! is_scalar($value) || trim((string) $value) === '') {
                        return;
                    }

                    JsonPathSql::applyTextLike($query, $jsonPath, trim((string) $value));
                });
        }

        if ($def->type === CustomFieldType::Number) {
            return NumberRangeFilter::make($columnKey, $def->label)->jsonPath($jsonPath);
        }

        if ($def->type === CustomFieldType::Money) {
            $filter = NumberRangeFilter::make($columnKey, $def->label)->jsonPath($jsonPath);

            if ($def->minorUnits) {
                $filter->multiplier(10 ** Iso4217::exponent($def->currency ?? 'USD'));
            }

            return $filter;
        }

        if ($def->type === CustomFieldType::Boolean) {
            return BooleanFilter::make($columnKey, $def->label)->jsonPath($jsonPath);
        }

        if ($def->type === CustomFieldType::Date) {
            $filter = DateRangeFilter::make($columnKey, $def->label)->jsonPath($jsonPath);

            if (($def->dateFormat ?? 'date') !== 'datetime') {
                $filter->whereDate(true);
            }

            return $filter;
        }

        if ($def->type === CustomFieldType::Select) {
            return SelectFilter::make($columnKey, $def->label)
                ->options($options)
                ->jsonPath($jsonPath);
        }

        return MultiSelectFilter::make($columnKey, $def->label)
            ->options($options)
            ->jsonPath($jsonPath)
            ->jsonArray()
            ->query(static function (Builder|QueryBuilder $query, mixed $value) use ($jsonPath): void {
                if (! is_array($value) || $value === []) {
                    return;
                }

                $values = array_values(array_map(
                    static fn (mixed $item): string => (string) $item,
                    array_filter($value, static fn (mixed $item): bool => $item !== null && $item !== ''),
                ));

                if ($values === []) {
                    return;
                }

                self::applyJsonArrayContainment($query, $jsonPath, $values);
            });
    }

    /**
     * @param  list<array{value: string, label: string, tone?: string}>  $options
     * @return Filter<Model>
     */
    private function buildEavFilter(CustomFieldDefinition $def, string $columnKey, array $options): Filter
    {
        $eavRelation = (string) $def->storage->eavRelation;
        $eavLookupKey = self::resolveEavLookupKey($def);
        $keyColumn = $def->storage->eavKeyColumn;
        $valueColumn = $def->storage->eavValueColumn;

        if ($def->type === CustomFieldType::Text) {
            return CallbackFilter::make($columnKey, $def->label)
                ->inputType('text')
                ->query(static function (Builder $query, mixed $value) use ($eavRelation, $eavLookupKey, $keyColumn, $valueColumn): void {
                    if (! is_scalar($value) || trim((string) $value) === '') {
                        return;
                    }

                    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $value));

                    $query->whereHas($eavRelation, static function (Builder $sub) use ($eavLookupKey, $keyColumn, $valueColumn, $escaped): void {
                        $sub->where($sub->getModel()->qualifyColumn($keyColumn), '=', $eavLookupKey);
                        self::applySubqueryLikeMatch($sub, $sub->getModel()->qualifyColumn($valueColumn), "%{$escaped}%");
                    });
                });
        }

        if ($def->type === CustomFieldType::Number || $def->type === CustomFieldType::Money) {
            $filter = NumberRangeFilter::make($columnKey, $def->label);

            if ($def->type === CustomFieldType::Money && $def->minorUnits) {
                $filter->multiplier(10 ** Iso4217::exponent($def->currency ?? 'USD'));
            }

            return $filter->query(static function (Builder $query, mixed $value) use ($eavRelation, $eavLookupKey, $keyColumn, $valueColumn): void {
                if (! is_array($value)) {
                    return;
                }

                $min = is_numeric($value['min'] ?? null) ? (float) $value['min'] : null;
                $max = is_numeric($value['max'] ?? null) ? (float) $value['max'] : null;

                if ($min === null && $max === null) {
                    return;
                }

                $query->whereHas($eavRelation, static function (Builder $sub) use ($eavLookupKey, $keyColumn, $valueColumn, $min, $max): void {
                    $sub->where($sub->getModel()->qualifyColumn($keyColumn), '=', $eavLookupKey);
                    $qualifiedVal = $sub->getModel()->qualifyColumn($valueColumn);
                    $wrapped = $sub->getQuery()->getGrammar()->wrap($qualifiedVal);
                    $numExpr = self::eavNumericOrScalarExpression($wrapped, $sub->getConnection()->getDriverName(), CustomFieldType::Number);

                    if ($min !== null) {
                        $sub->whereRaw("{$numExpr} >= ?", [$min]);
                    }

                    if ($max !== null) {
                        $sub->whereRaw("{$numExpr} <= ?", [$max]);
                    }
                });
            });
        }

        if ($def->type === CustomFieldType::Boolean) {
            return BooleanFilter::make($columnKey, $def->label)
                ->query(static function (Builder $query, mixed $bool) use ($eavRelation, $eavLookupKey, $keyColumn, $valueColumn): void {
                    if (! is_bool($bool)) {
                        return;
                    }

                    $query->whereHas($eavRelation, static function (Builder $sub) use ($eavLookupKey, $keyColumn, $valueColumn, $bool): void {
                        $sub->where($sub->getModel()->qualifyColumn($keyColumn), '=', $eavLookupKey);
                        $wrapped = $sub->getQuery()->getGrammar()->wrap($sub->getModel()->qualifyColumn($valueColumn));
                        $candidates = $bool ? "('1', 'true')" : "('0', 'false')";
                        $sub->whereRaw("LOWER({$wrapped}) IN {$candidates}");
                    });
                });
        }

        if ($def->type === CustomFieldType::Date) {
            $isDatetime = ($def->dateFormat ?? 'date') === 'datetime';

            return DateRangeFilter::make($columnKey, $def->label)
                ->whereDate(! $isDatetime)
                ->query(static function (Builder $query, mixed $value, TableQueryContext $context) use ($eavRelation, $eavLookupKey, $keyColumn, $valueColumn, $isDatetime): void {
                    if (! is_array($value)) {
                        return;
                    }

                    $tz = $context->state->timezone !== '' ? $context->state->timezone : 'UTC';
                    [$start, $end] = self::resolveDateBoundsFromFilter($value, $context->state->now, $tz);

                    if ($start === null && $end === null) {
                        return;
                    }

                    $query->whereHas($eavRelation, static function (Builder $sub) use ($eavLookupKey, $keyColumn, $valueColumn, $start, $end, $isDatetime): void {
                        $sub->where($sub->getModel()->qualifyColumn($keyColumn), '=', $eavLookupKey);
                        $qualifiedVal = $sub->getModel()->qualifyColumn($valueColumn);
                        $driver = $sub->getConnection()->getDriverName();
                        $wrapped = $sub->getQuery()->getGrammar()->wrap($qualifiedVal);

                        if (! $isDatetime) {
                            $dateExpr = self::eavDateExpression($wrapped, $driver);

                            if ($dateExpr !== null) {
                                if ($start !== null) {
                                    $sub->whereRaw("{$dateExpr} >= ?", [$start->toDateString()]);
                                }

                                if ($end !== null) {
                                    $sub->whereRaw("{$dateExpr} <= ?", [$end->toDateString()]);
                                }

                                return;
                            }

                            if ($start !== null) {
                                $sub->whereDate($qualifiedVal, '>=', $start->toDateString());
                            }

                            if ($end !== null) {
                                $sub->whereDate($qualifiedVal, '<=', $end->toDateString());
                            }

                            return;
                        }

                        if ($driver === 'sqlite') {
                            if ($start !== null) {
                                $sub->whereRaw("datetime({$wrapped}) >= ?", [$start->utc()->format('Y-m-d H:i:s')]);
                            }

                            if ($end !== null) {
                                $sub->whereRaw("datetime({$wrapped}) <= ?", [$end->utc()->format('Y-m-d H:i:s')]);
                            }

                            return;
                        }

                        $dtExpr = self::eavDatetimeExpression($wrapped, $driver);

                        if ($start !== null) {
                            $sub->whereRaw("{$dtExpr} >= ?", [$start->utc()->toIso8601ZuluString()]);
                        }

                        if ($end !== null) {
                            $sub->whereRaw("{$dtExpr} <= ?", [$end->utc()->toIso8601ZuluString()]);
                        }
                    });
                });
        }

        if ($def->type === CustomFieldType::Select) {
            return SelectFilter::make($columnKey, $def->label)
                ->options($options)
                ->query(static function (Builder $query, mixed $value) use ($eavRelation, $eavLookupKey, $keyColumn, $valueColumn): void {
                    if ($value === null || $value === '') {
                        return;
                    }

                    $query->whereHas($eavRelation, static function (Builder $sub) use ($eavLookupKey, $keyColumn, $valueColumn, $value): void {
                        $sub->where($sub->getModel()->qualifyColumn($keyColumn), '=', $eavLookupKey)
                            ->where($sub->getModel()->qualifyColumn($valueColumn), '=', (string) $value);
                    });
                });
        }

        return MultiSelectFilter::make($columnKey, $def->label)
            ->options($options)
            ->query(static function (Builder $query, mixed $value) use ($eavRelation, $eavLookupKey, $keyColumn, $valueColumn): void {
                if (! is_array($value) || $value === []) {
                    return;
                }

                $values = array_values(array_map(
                    static fn (mixed $item): string => (string) $item,
                    array_filter($value, static fn (mixed $item): bool => $item !== null && $item !== ''),
                ));

                if ($values === []) {
                    return;
                }

                $query->whereHas($eavRelation, static function (Builder $sub) use ($eavLookupKey, $keyColumn, $valueColumn, $values): void {
                    $sub->where($sub->getModel()->qualifyColumn($keyColumn), '=', $eavLookupKey);
                    $qualifiedVal = $sub->getModel()->qualifyColumn($valueColumn);
                    $driver = $sub->getConnection()->getDriverName();
                    $wrapped = $sub->getQuery()->getGrammar()->wrap($qualifiedVal);
                    $placeholders = implode(', ', array_fill(0, count($values), '?'));

                    $sub->where(static function (Builder $inner) use ($qualifiedVal, $values, $driver, $wrapped, $placeholders): void {
                        $inner->whereIn($qualifiedVal, $values);

                        if ($driver === 'sqlite') {
                            $inner->orWhereRaw(
                                "CASE WHEN json_valid({$wrapped}) = 1 AND json_type({$wrapped}) = 'array' THEN EXISTS (SELECT 1 FROM json_each({$wrapped}) WHERE value IN ({$placeholders})) ELSE 0 END = 1",
                                $values,
                            );

                            foreach ($values as $v) {
                                if (! str_contains($v, ',')) {
                                    $inner->orWhereRaw(
                                        "CASE WHEN json_valid({$wrapped}) = 1 AND json_type({$wrapped}) = 'array' THEN 0 ELSE INSTR(',' || REPLACE(REPLACE(COALESCE({$wrapped}, ''), ', ', ','), ' ,', ',') || ',', ?) > 0 END = 1",
                                        [','.$v.','],
                                    );
                                }
                            }
                        } elseif ($driver === 'pgsql') {
                            $jsonArrayRegex = '^\s*\[(?:\s*(?:"(?:[^"\\\\[:cntrl:]]|\\\\(?:["\\\\/bfnrt]|u[0-9a-fA-F]{4}))*"|-?(?:0|[1-9][0-9]*)(?:[.][0-9]+)?(?:[eE][+-]?[0-9]+)?|true|false|null)(?:\s*,\s*(?:"(?:[^"\\\\[:cntrl:]]|\\\\(?:["\\\\/bfnrt]|u[0-9a-fA-F]{4}))*"|-?(?:0|[1-9][0-9]*)(?:[.][0-9]+)?(?:[eE][+-]?[0-9]+)?|true|false|null))*)?\s*\]\s*$';

                            $inner->orWhereRaw(
                                "CASE WHEN COALESCE({$wrapped}, '') ~ '{$jsonArrayRegex}' THEN (CASE WHEN jsonb_typeof({$wrapped}::jsonb) = 'array' THEN EXISTS (SELECT 1 FROM jsonb_array_elements_text({$wrapped}::jsonb) AS _tabula_elem(val) WHERE _tabula_elem.val IN ({$placeholders})) ELSE FALSE END) ELSE EXISTS (SELECT 1 FROM unnest(string_to_array(COALESCE({$wrapped}, ''), ',')) AS _tabula_csv(item) WHERE BTRIM(_tabula_csv.item) IN ({$placeholders})) END",
                                [...$values, ...$values],
                            );
                        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
                            foreach ($values as $v) {
                                $inner->orWhereRaw(
                                    "CASE WHEN JSON_VALID({$wrapped}) = 1 AND JSON_TYPE(JSON_EXTRACT({$wrapped}, '$')) = 'ARRAY' THEN JSON_CONTAINS({$wrapped}, JSON_QUOTE(?)) ELSE 0 END = 1",
                                    [$v],
                                );

                                if (! str_contains($v, ',')) {
                                    $inner->orWhereRaw(
                                        "CASE WHEN JSON_VALID({$wrapped}) = 1 THEN 0 ELSE FIND_IN_SET(?, REPLACE(REPLACE(COALESCE({$wrapped}, ''), ', ', ','), ' ,', ',')) > 0 END = 1",
                                        [$v],
                                    );
                                }
                            }
                        }
                    });
                });
            });
    }

    /**
     * @param  list<string>  $optionKeys
     * @param  list<mixed>  $rules
     * @return array{0: ImportColumn, 1: Closure(Model, array<string, mixed>, Request, bool): mixed|null}
     */
    private function buildImport(
        CustomFieldDefinition $def,
        string $columnKey,
        array $optionKeys,
        array $rules,
    ): array {
        $col = ImportColumn::make($columnKey, $def->label);

        if ($def->required) {
            $col->required();
        } else {
            $col->nullable();
        }

        if ($def->defaultValue !== null) {
            $col->default($def->defaultValue);
        }

        $importRules = $rules;

        switch ($def->type) {
            case CustomFieldType::Text:
                if (! in_array('string', $importRules, true)) {
                    $importRules = ['string', ...$importRules];
                }
                break;

            case CustomFieldType::Number:
                $col->transform(static function (mixed $v): mixed {
                    if ($v === null || $v === '' || ! is_numeric($v)) {
                        return $v;
                    }

                    $str = (string) $v;

                    return str_contains($str, '.') ? (float) $str : (int) $str;
                });

                if (! in_array('numeric', $importRules, true) && ! in_array('integer', $importRules, true)) {
                    $importRules = ['numeric', ...$importRules];
                }
                break;

            case CustomFieldType::Money:
                $minorUnits = $def->minorUnits;
                $factor = 10 ** Iso4217::exponent($def->currency ?? 'USD');
                $col->transform(static function (mixed $v) use ($minorUnits, $factor): mixed {
                    if ($v === null || $v === '' || ! is_numeric($v)) {
                        return $v;
                    }

                    if ($minorUnits) {
                        return (int) round(((float) $v) * $factor);
                    }

                    $str = (string) $v;

                    return str_contains($str, '.') ? (float) $str : (int) $str;
                });

                if (! in_array('numeric', $importRules, true) && ! in_array('integer', $importRules, true)) {
                    $importRules = ['numeric', ...$importRules];
                }
                break;

            case CustomFieldType::Boolean:
                $col->transform(static function (mixed $v): mixed {
                    if ($v === null || $v === '' || is_bool($v)) {
                        return $v;
                    }

                    if (is_scalar($v)) {
                        return match (strtolower(trim((string) $v))) {
                            '1', 'true', 'yes', 'on' => true,
                            '0', 'false', 'no', 'off' => false,
                            default => $v,
                        };
                    }

                    return $v;
                });

                if (! in_array('boolean', $importRules, true)) {
                    $importRules = ['boolean', ...$importRules];
                }
                break;

            case CustomFieldType::Date:
                $isDatetime = ($def->dateFormat ?? 'date') === 'datetime';
                $col->transform(static function (mixed $v) use ($isDatetime): mixed {
                    if ($v === null || $v === '' || ! is_scalar($v)) {
                        return $v;
                    }

                    try {
                        $parsed = CarbonImmutable::parse((string) $v);

                        return $isDatetime ? $parsed->utc()->toIso8601ZuluString() : $parsed->format('Y-m-d');
                    } catch (Throwable) {
                        return $v;
                    }
                });

                if (! in_array('date', $importRules, true)) {
                    $importRules = ['date', ...$importRules];
                }
                break;

            case CustomFieldType::Select:
                $importRules = ['string', Rule::in($optionKeys), ...$importRules];
                break;

            case CustomFieldType::MultiSelect:
                $col->transform(static function (mixed $v): mixed {
                    if ($v === null || $v === '') {
                        return null;
                    }

                    if (is_array($v)) {
                        return array_values(array_filter(array_map(
                            static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '',
                            $v,
                        ), static fn (string $s): bool => $s !== ''));
                    }

                    if (is_string($v)) {
                        $trimmed = trim($v);

                        if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) {
                            $decoded = json_decode($trimmed, true);

                            if (is_array($decoded)) {
                                return array_values(array_filter(array_map(
                                    static fn (mixed $item): string => is_scalar($item) ? trim((string) $item) : '',
                                    $decoded,
                                ), static fn (string $s): bool => $s !== ''));
                            }
                        }

                        return array_values(array_filter(
                            array_map('trim', explode(',', $trimmed)),
                            static fn (string $s): bool => $s !== '',
                        ));
                    }

                    return $v;
                });

                $importRules = [
                    'array',
                    static function (string $attribute, mixed $value, Closure $fail) use ($optionKeys): void {
                        if (! is_array($value)) {
                            return;
                        }

                        foreach ($value as $item) {
                            if (! is_scalar($item) || ! in_array((string) $item, $optionKeys, true)) {
                                $fail("Invalid selection value in [{$attribute}].");

                                return;
                            }
                        }
                    },
                    ...$importRules,
                ];
                break;
        }

        $col->rules($importRules);

        if ($def->storage->mode === CustomFieldStorage::MODE_JSON) {
            $jsonPath = $def->storage->toJsonPath();

            if ($jsonPath !== null) {
                $col->jsonPath($jsonPath);
            }

            return [$col, null];
        }

        $col->afterSaveOnly(true);
        $eavRelation = (string) $def->storage->eavRelation;

        $afterHook = static function (Model $savedModel, array $validatedRow) use ($eavRelation, $def, $columnKey): void {
            if (! array_key_exists($columnKey, $validatedRow)) {
                return;
            }

            $encoded = self::encodeEavValue($validatedRow[$columnKey], $def);
            DB::transaction(static function () use ($savedModel, $eavRelation, $def, $encoded): void {
                self::upsertEavValue($savedModel, $eavRelation, $def, $encoded);
            });
        };

        return [$col, $afterHook];
    }

    /**
     * @return array<string, mixed>
     */
    private static function extractEavMap(mixed $row, string $relation, string $keyColumn, string $valueColumn): array
    {
        if (! $row instanceof Model) {
            return [];
        }

        if (! $row->relationLoaded($relation)) {
            $row->load($relation);
        }

        $relCollection = $row->getRelation($relation);
        $sig = $relCollection instanceof EloquentCollection
            ? spl_object_id($relCollection).':'.$relCollection->count()
            : 'none';

        self::$eavRowCache ??= new WeakMap;
        $bucket = self::$eavRowCache[$row] ?? [];

        if (isset($bucket[$relation]) && $bucket[$relation]['sig'] === $sig) {
            return $bucket[$relation]['map'];
        }

        $map = [];

        if (is_iterable($relCollection)) {
            foreach ($relCollection as $item) {
                $k = $item instanceof Model ? $item->getAttribute($keyColumn) : data_get($item, $keyColumn);
                $v = $item instanceof Model ? $item->getAttribute($valueColumn) : data_get($item, $valueColumn);

                if (is_scalar($k)) {
                    $map[(string) $k] = $v;
                }
            }
        }

        $bucket[$relation] = ['sig' => $sig, 'map' => $map];
        self::$eavRowCache[$row] = $bucket;

        return $map;
    }

    private static function decodeEavValue(mixed $raw, CustomFieldDefinition $def): mixed
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return match ($def->type) {
            CustomFieldType::Number, CustomFieldType::Money => is_numeric($raw)
                ? (($def->type === CustomFieldType::Money && $def->minorUnits) || ! str_contains((string) $raw, '.')
                    ? (int) $raw
                    : (float) $raw)
                : $raw,
            CustomFieldType::Boolean => is_bool($raw)
                ? $raw
                : filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            CustomFieldType::MultiSelect => self::decodeEavMultiSelect($raw),
            default => $raw,
        };
    }

    /**
     * @return list<string>
     */
    private static function decodeEavMultiSelect(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_map('strval', $raw));
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            if (is_array($decoded)) {
                return array_values(array_map('strval', $decoded));
            }

            return array_values(array_filter(
                array_map('trim', explode(',', $raw)),
                static fn (string $part): bool => $part !== '',
            ));
        }

        return [];
    }

    private static function encodeEavValue(mixed $value, CustomFieldDefinition $def): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return ($def->dateFormat ?? 'date') === 'datetime'
                ? CarbonImmutable::instance($value)->utc()->toIso8601ZuluString()
                : CarbonImmutable::instance($value)->format('Y-m-d');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if ($def->type === CustomFieldType::MultiSelect || is_array($value)) {
            $list = is_array($value) ? array_values(array_map('strval', $value)) : [(string) $value];

            return json_encode($list, JSON_THROW_ON_ERROR);
        }

        return (string) $value;
    }

    private static function resolveEavLookupKey(CustomFieldDefinition $def): string
    {
        return $def->storage->eavFieldId ?? $def->key;
    }

    private static function upsertEavValue(Model $row, string $relationName, CustomFieldDefinition $def, mixed $encoded): void
    {
        $row->{$relationName}()->updateOrCreate(
            [$def->storage->eavKeyColumn => self::resolveEavLookupKey($def)],
            [$def->storage->eavValueColumn => $encoded],
        );
    }

    private static function eavNumericOrScalarExpression(string $wrappedVal, string $driver, CustomFieldType $type): string
    {
        if ($type !== CustomFieldType::Number && $type !== CustomFieldType::Money) {
            return $wrappedVal;
        }

        return match ($driver) {
            'pgsql' => "CASE WHEN BTRIM(COALESCE({$wrappedVal}, '')) ~ '^-?[0-9]+(?:[.][0-9]+)?$' THEN BTRIM({$wrappedVal})::numeric ELSE NULL END",
            'mysql', 'mariadb' => "CASE WHEN TRIM(COALESCE({$wrappedVal}, '')) REGEXP '^-?[0-9]+([.][0-9]+)?$' THEN CAST(TRIM({$wrappedVal}) AS DECIMAL(20,6)) ELSE NULL END",
            default => "CAST((CASE WHEN TRIM(COALESCE({$wrappedVal}, '')) != '' AND (TRIM({$wrappedVal}) GLOB '[0-9]*' OR TRIM({$wrappedVal}) GLOB '-[0-9]*') AND TRIM({$wrappedVal}) NOT GLOB '*[^0-9.-]*' AND TRIM({$wrappedVal}) NOT GLOB '*.*.*' AND TRIM({$wrappedVal}) NOT GLOB '?*-*' AND TRIM({$wrappedVal}) NOT GLOB '-.*' AND TRIM({$wrappedVal}) NOT GLOB '*.' THEN TRIM({$wrappedVal}) ELSE NULL END) AS REAL)",
        };
    }

    private static function eavDateExpression(string $wrappedVal, string $driver): ?string
    {
        return match ($driver) {
            'pgsql' => "CASE WHEN BTRIM(COALESCE({$wrappedVal}, '')) ~ '^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])(?:$|[T ])' THEN SUBSTRING(BTRIM({$wrappedVal}) FROM 1 FOR 10) ELSE NULL END",
            'mysql', 'mariadb' => "CASE WHEN TRIM(COALESCE({$wrappedVal}, '')) REGEXP '^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])($|[T ])' THEN LEFT(TRIM({$wrappedVal}), 10) ELSE NULL END",
            default => null,
        };
    }

    private static function eavDatetimeExpression(string $wrappedVal, string $driver): string
    {
        return match ($driver) {
            'pgsql' => "CASE WHEN BTRIM(COALESCE({$wrappedVal}, '')) ~ '^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])(?:[T ](?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:[.][0-9]+)?(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])?)?$' THEN BTRIM({$wrappedVal})::timestamptz ELSE NULL END",
            default => "CASE WHEN TRIM(COALESCE({$wrappedVal}, '')) REGEXP '^[0-9]{4}-(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])([T ]([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](Z|[+-][0-9]{2}:[0-9]{2})?)?$' THEN REPLACE(REPLACE(TRIM({$wrappedVal}), '+00:00', 'Z'), ' ', 'T') ELSE NULL END",
        };
    }

    /**
     * @param  Builder<Model>  $sub
     */
    private static function applySubqueryLikeMatch(Builder $sub, string $qualifiedVal, string $pattern): void
    {
        $driver = $sub->getConnection()->getDriverName();
        $wrapped = $sub->getQuery()->getGrammar()->wrap($qualifiedVal);

        if ($driver === 'pgsql') {
            $sub->whereRaw("{$wrapped} ILIKE ? ESCAPE '\\'", [$pattern]);
        } else {
            $sub->whereRaw("LOWER({$wrapped}) LIKE ? ESCAPE '\\'", [mb_strtolower($pattern, 'UTF-8')]);
        }
    }

    /**
     * @param  Builder<Model>|QueryBuilder  $query
     * @param  list<string>  $values
     */
    private static function applyJsonArrayContainment(Builder|QueryBuilder $query, string $jsonPath, array $values): void
    {
        JsonPathSql::applyArrayContainment($query, $jsonPath, $values);
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    private static function resolveDateBoundsFromFilter(array $value, string $frozenNow, string $timezone): array
    {
        $presetRaw = $value['preset'] ?? null;

        if (is_string($presetRaw) && $presetRaw !== '') {
            $preset = DatePreset::tryFrom($presetRaw);

            if ($preset === null) {
                return [null, null];
            }

            $now = CarbonImmutable::parse($frozenNow !== '' ? $frozenNow : 'now', 'UTC')->setTimezone($timezone);

            return match ($preset) {
                DatePreset::Today => [$now->startOfDay(), $now->endOfDay()],
                DatePreset::Yesterday => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
                DatePreset::Last7Days => [$now->subDays(6)->startOfDay(), $now->endOfDay()],
                DatePreset::Last30Days => [$now->subDays(29)->startOfDay(), $now->endOfDay()],
                DatePreset::ThisMonth => [$now->startOfMonth()->startOfDay(), $now->endOfMonth()->endOfDay()],
                DatePreset::LastMonth => [
                    $now->subMonthNoOverflow()->startOfMonth()->startOfDay(),
                    $now->subMonthNoOverflow()->endOfMonth()->endOfDay(),
                ],
                DatePreset::ThisQuarter => [$now->startOfQuarter()->startOfDay(), $now->endOfQuarter()->endOfDay()],
                DatePreset::YearToDate => [$now->startOfYear()->startOfDay(), $now->endOfDay()],
            };
        }

        $fromRaw = $value['from'] ?? null;
        $toRaw = $value['to'] ?? null;

        $from = is_string($fromRaw) && $fromRaw !== ''
            ? CarbonImmutable::createFromFormat('Y-m-d', $fromRaw, $timezone)?->startOfDay()
            : null;
        $to = is_string($toRaw) && $toRaw !== ''
            ? CarbonImmutable::createFromFormat('Y-m-d', $toRaw, $timezone)?->endOfDay()
            : null;

        return [$from, $to];
    }

    /**
     * @param  list<mixed>  $rules
     */
    private static function rulesAllowNegative(array $rules): bool
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && preg_match('/^min:(-\d+(?:\.\d+)?)$/i', $rule) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function resolveRootModel(AbstractTable $table): ?Model
    {
        if ($table->dataSource() !== null) {
            return null;
        }

        try {
            return $table->query()->getModel();
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveTenantToken(Request $request, CustomFieldProvider $provider): ?string
    {
        if ($provider instanceof DatabaseCustomFieldProvider) {
            return $provider->resolveTenantScope($request) ?? '__null__';
        }

        $resolver = $this->config->getTenantResolver();

        if ($resolver !== null) {
            $val = ScalarNormalizer::toNullableString($resolver($request));

            return $val !== null && $val !== '' ? $val : '__null__';
        }

        $container = Container::getInstance();

        if ($container->bound(PreferenceManager::class)) {
            $prefScope = $container->make(PreferenceManager::class)->resolveTenantScope($request);

            return $prefScope ?? '__null__';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        $container = Container::getInstance();

        if ($container->bound('log')) {
            $container->make('log')->warning($message, $context);
        }
    }
}
