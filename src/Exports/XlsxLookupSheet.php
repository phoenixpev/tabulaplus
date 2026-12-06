<?php

declare(strict_types=1);

namespace Tabula\Exports;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\Columns\Column;
use Tabula\Components\Cells\EnumCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Exports\Drivers\CsvExportDriver;
use Throwable;
use Traversable;
use UnitEnum;

/**
 * Minimal reference lookup worksheet definition (Ref_*) for multi-sheet XLSX exports and import templates.
 */
final readonly class XlsxLookupSheet
{
    public string $sheetName;

    public int $maxValidationRows;

    /**
     * @param  list<string>  $headers
     * @param  list<list<scalar|null>>  $rows
     */
    public function __construct(
        public string $columnKey,
        string $sheetName,
        public array $headers,
        public array $rows,
        public bool $allowMultiple = false,
        int $maxValidationRows = 1000,
    ) {
        $this->sheetName = self::sanitizeSheetName($sheetName);
        $this->maxValidationRows = max(1, $maxValidationRows);
    }

    /**
     * Build a 1-column or 2-column lookup worksheet from static options (list of strings, list of {value,label}, or value => label map).
     *
     * @param  array<array-key, mixed>  $options
     */
    public static function make(
        string $columnKey,
        string $sheetName,
        array $options,
        ?string $valueHeader = 'Value',
        ?string $labelHeader = null,
        bool $allowMultiple = false,
        int $maxValidationRows = 1000,
    ): self {
        $resolvedValueHeader = $valueHeader ?? 'Value';

        if ($options === []) {
            $headers = $labelHeader !== null ? [$resolvedValueHeader, $labelHeader] : [$resolvedValueHeader];

            return new self(
                columnKey: $columnKey,
                sheetName: $sheetName,
                headers: $headers,
                rows: [],
                allowMultiple: $allowMultiple,
                maxValidationRows: $maxValidationRows,
            );
        }

        if (array_is_list($options)) {
            $first = $options[0];

            if (is_array($first) && array_key_exists('value', $first)) {
                $headers = [$resolvedValueHeader, $labelHeader ?? 'Label'];
                $rows = [];

                foreach ($options as $option) {
                    if (! is_array($option)) {
                        continue;
                    }

                    $rows[] = [
                        self::sanitizeCell($option['value'] ?? null),
                        self::sanitizeCell($option['label'] ?? $option['value'] ?? null),
                    ];
                }

                return new self(
                    columnKey: $columnKey,
                    sheetName: $sheetName,
                    headers: $headers,
                    rows: $rows,
                    allowMultiple: $allowMultiple,
                    maxValidationRows: $maxValidationRows,
                );
            }

            $rows = [];

            foreach ($options as $option) {
                $rows[] = [self::sanitizeCell($option)];
            }

            return new self(
                columnKey: $columnKey,
                sheetName: $sheetName,
                headers: [$resolvedValueHeader],
                rows: $rows,
                allowMultiple: $allowMultiple,
                maxValidationRows: $maxValidationRows,
            );
        }

        $headers = [$resolvedValueHeader, $labelHeader ?? 'Label'];
        $rows = [];

        foreach ($options as $value => $label) {
            $rows[] = [
                self::sanitizeCell($value),
                self::sanitizeCell($label),
            ];
        }

        return new self(
            columnKey: $columnKey,
            sheetName: $sheetName,
            headers: $headers,
            rows: $rows,
            allowMultiple: $allowMultiple,
            maxValidationRows: $maxValidationRows,
        );
    }

    /**
     * Build a minimal 1-2 column lookup worksheet from an Eloquent/Query Builder or Closure selecting only the lookup columns.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder|Closure  $query
     */
    public static function fromQuery(
        string $columnKey,
        string $sheetName,
        EloquentBuilder|QueryBuilder|Closure $query,
        string $valueColumn,
        ?string $labelColumn = null,
        bool $allowMultiple = false,
        int $limit = 500,
        ?string $valueHeader = null,
        ?string $labelHeader = null,
        int $maxValidationRows = 1000,
    ): self {
        $resolved = $query instanceof Closure ? $query() : clone $query;

        if (! $resolved instanceof EloquentBuilder && ! $resolved instanceof QueryBuilder) {
            throw new InvalidArgumentException('XlsxLookupSheet::fromQuery() expects an Eloquent or Query Builder instance.');
        }

        $selectColumns = $labelColumn !== null ? [$valueColumn, $labelColumn] : [$valueColumn];
        $effectiveLimit = max(1, $limit);

        if ($resolved instanceof EloquentBuilder) {
            $records = (clone $resolved)
                ->setEagerLoads([])
                ->select($selectColumns)
                ->limit($effectiveLimit)
                ->get();
        } else {
            $records = (clone $resolved)
                ->select($selectColumns)
                ->limit($effectiveLimit)
                ->get();
        }

        $valKey = str_contains($valueColumn, '.') ? Str::afterLast($valueColumn, '.') : $valueColumn;
        $lblKey = $labelColumn !== null && str_contains($labelColumn, '.')
            ? Str::afterLast($labelColumn, '.')
            : $labelColumn;

        $resolvedValueHeader = $valueHeader ?? 'Value';
        $headers = $labelColumn !== null
            ? [$resolvedValueHeader, $labelHeader ?? 'Label']
            : [$resolvedValueHeader];

        $rows = [];

        foreach ($records as $record) {
            $val = data_get($record, $valKey);

            if ($lblKey !== null) {
                $rows[] = [
                    self::sanitizeCell($val),
                    self::sanitizeCell(data_get($record, $lblKey)),
                ];
            } else {
                $rows[] = [self::sanitizeCell($val)];
            }
        }

        return new self(
            columnKey: $columnKey,
            sheetName: $sheetName,
            headers: $headers,
            rows: $rows,
            allowMultiple: $allowMultiple,
            maxValidationRows: $maxValidationRows,
        );
    }

    /**
     * Build a minimal 1-column hierarchical lookup worksheet ("Parent > Child") from a parent query and child relation.
     *
     * @param  EloquentBuilder<Model>|Closure  $parentQuery
     */
    public static function fromNestedQuery(
        string $columnKey,
        string $sheetName,
        EloquentBuilder|Closure $parentQuery,
        string $childRelation,
        string $parentColumn,
        string $childColumn,
        string $pathDelimiter = ' > ',
        bool $allowMultiple = true,
        int $limit = 500,
        ?string $valueHeader = null,
        int $maxValidationRows = 1000,
    ): self {
        $resolved = $parentQuery instanceof Closure ? $parentQuery() : clone $parentQuery;

        if (! $resolved instanceof EloquentBuilder) {
            throw new InvalidArgumentException('XlsxLookupSheet::fromNestedQuery() expects an Eloquent Builder instance.');
        }

        if (trim($childRelation) === '' || trim($parentColumn) === '' || trim($childColumn) === '' || $pathDelimiter === '') {
            throw new InvalidArgumentException('XlsxLookupSheet::fromNestedQuery() requires non-empty relation, columns, and delimiter.');
        }

        $parentModel = $resolved->getModel();

        if (! Column::isSafeRelationMethod($parentModel, $childRelation)) {
            throw new InvalidArgumentException("Relation [{$childRelation}] is not a safe Eloquent relation on ".$parentModel::class.'.');
        }

        try {
            $rel = Relation::noConstraints(static fn (): mixed => $parentModel->{$childRelation}());
        } catch (Throwable $e) {
            throw new InvalidArgumentException("Unable to inspect relation [{$childRelation}] on ".$parentModel::class.'.', 0, $e);
        }

        if (! $rel instanceof Relation) {
            throw new InvalidArgumentException("Method [{$childRelation}] on ".$parentModel::class.' did not return an Eloquent Relation.');
        }

        $parentLocalKey = match (true) {
            $rel instanceof HasOneOrMany => $rel->getLocalKeyName(),
            $rel instanceof BelongsToMany => $rel->getParentKeyName(),
            $rel instanceof BelongsTo => $rel->getForeignKeyName(),
            default => $parentModel->getKeyName(),
        };

        $parentSelect = array_values(array_unique([
            $parentModel->qualifyColumn($parentLocalKey),
            $parentModel->qualifyColumn($parentColumn),
        ]));

        $childModel = $rel->getRelated();
        $childSelect = match (true) {
            $rel instanceof BelongsToMany => array_values(array_unique([
                $childModel->qualifyColumn($rel->getRelatedKeyName()),
                $childModel->qualifyColumn($childColumn),
            ])),
            $rel instanceof HasOneOrMany => array_values(array_unique([
                $childModel->qualifyColumn($childModel->getKeyName()),
                $rel->getQualifiedForeignKeyName(),
                $childModel->qualifyColumn($childColumn),
            ])),
            $rel instanceof BelongsTo => array_values(array_unique([
                $childModel->qualifyColumn($rel->getOwnerKeyName()),
                $childModel->qualifyColumn($childColumn),
            ])),
            default => ['*'],
        };

        $effectiveLimit = max(1, $limit);
        $parents = (clone $resolved)
            ->setEagerLoads([])
            ->select($parentSelect)
            ->with([
                $childRelation => static function (Relation $relation) use ($childSelect): void {
                    $relation->select($childSelect);
                },
            ])
            ->limit($effectiveLimit)
            ->get();

        $parentAttrKey = str_contains($parentColumn, '.') ? Str::afterLast($parentColumn, '.') : $parentColumn;
        $childAttrKey = str_contains($childColumn, '.') ? Str::afterLast($childColumn, '.') : $childColumn;

        $rows = [];
        $seen = [];

        foreach ($parents as $parent) {
            $parentStr = self::extractDisplayString(data_get($parent, $parentAttrKey));

            if ($parentStr === null) {
                continue;
            }

            $children = $parent->getRelation($childRelation);
            $childList = match (true) {
                $children instanceof Model => [$children],
                $children instanceof Traversable => iterator_to_array($children, false),
                is_array($children) => $children,
                default => [],
            };

            foreach ($childList as $child) {
                $childStr = self::extractDisplayString(data_get($child, $childAttrKey));

                if ($childStr === null) {
                    continue;
                }

                $combined = CsvExportDriver::sanitizeFormula($parentStr.$pathDelimiter.$childStr);

                if (isset($seen[$combined])) {
                    continue;
                }

                $seen[$combined] = true;
                $rows[] = [$combined];

                if (count($rows) >= $effectiveLimit) {
                    break 2;
                }
            }
        }

        return new self(
            columnKey: $columnKey,
            sheetName: $sheetName,
            headers: [$valueHeader ?? 'Value'],
            rows: $rows,
            allowMultiple: $allowMultiple,
            maxValidationRows: $maxValidationRows,
        );
    }

    public static function sanitizeSheetName(string $sheetName): string
    {
        $cleaned = str_replace(['[', ']', ':', '*', '?', '/', '\\'], '', $sheetName);
        $cleaned = trim($cleaned, " \t\n\r\0\x0B'");

        if ($cleaned === '') {
            $cleaned = 'Lookup';
        }

        if (strcasecmp($cleaned, 'History') === 0 || ! str_starts_with($cleaned, 'Ref_')) {
            $cleaned = 'Ref_'.$cleaned;
        }

        $truncated = mb_substr($cleaned, 0, 31, 'UTF-8');
        $truncated = rtrim($truncated, " \t\n\r\0\x0B'");

        return $truncated !== '' && $truncated !== 'Ref_' ? $truncated : 'Ref_Lookup';
    }

    public function withSheetName(string $sheetName): self
    {
        return new self(
            columnKey: $this->columnKey,
            sheetName: $sheetName,
            headers: $this->headers,
            rows: $this->rows,
            allowMultiple: $this->allowMultiple,
            maxValidationRows: $this->maxValidationRows,
        );
    }

    /**
     * Merge explicit lookup sheets with optional auto-generated SelectCell/EnumCell lookups, filtered and deduplicated.
     *
     * @param  list<Column<mixed>>  $columns
     * @param  list<self>  $explicitSheets
     * @param  list<string>|null  $allowedColumnKeys
     * @return list<self>
     */
    public static function resolveForColumns(
        array $columns,
        array $explicitSheets,
        Request $request,
        bool $includeAutoLookups = true,
        ?array $allowedColumnKeys = null,
    ): array {
        $allowedMap = $allowedColumnKeys !== null ? array_flip($allowedColumnKeys) : null;
        $byColumnKey = [];

        foreach ($explicitSheets as $sheet) {
            if (! $sheet instanceof self) {
                continue;
            }

            if ($allowedMap !== null && ! isset($allowedMap[$sheet->columnKey])) {
                continue;
            }

            $byColumnKey[$sheet->columnKey] = $sheet;
        }

        if ($includeAutoLookups) {
            foreach ($columns as $column) {
                if (! $column instanceof Column) {
                    continue;
                }

                $colKey = $column->getKey();

                if ($allowedMap !== null && ! isset($allowedMap[$colKey])) {
                    continue;
                }

                if (isset($byColumnKey[$colKey])) {
                    continue;
                }

                $autoSheet = self::buildAutoLookupForColumn($column, $request);

                if ($autoSheet !== null) {
                    $byColumnKey[$colKey] = $autoSheet;
                }
            }
        }

        $usedNames = [];
        $deduplicated = [];

        foreach ($byColumnKey as $sheet) {
            $candidate = $sheet->sheetName;

            if (isset($usedNames[mb_strtolower($candidate, 'UTF-8')])) {
                $counter = 2;

                do {
                    $suffix = '_'.$counter;
                    $base = mb_substr($sheet->sheetName, 0, max(1, 31 - strlen($suffix)), 'UTF-8');
                    $candidate = self::sanitizeSheetName($base.$suffix);
                    $counter++;
                } while (isset($usedNames[mb_strtolower($candidate, 'UTF-8')]));

                $sheet = $sheet->withSheetName($candidate);
            }

            $usedNames[mb_strtolower($sheet->sheetName, 'UTF-8')] = true;
            $deduplicated[] = $sheet;
        }

        return $deduplicated;
    }

    /**
     * @param  Column<mixed>  $column
     */
    private static function buildAutoLookupForColumn(Column $column, Request $request): ?self
    {
        $component = $column->getComponent();
        $sheetName = 'Ref_'.Str::studly($column->getKey());

        if ($component instanceof SelectCell) {
            $props = $component->schemaProps($request);
            $options = $props['options'] ?? [];

            if ($options === []) {
                return null;
            }

            return self::makeFromValueLabelPairs($column->getKey(), $sheetName, $options);
        }

        if ($component instanceof EnumCell) {
            $enumClass = $component->getEnumClass();

            if ($enumClass === null || ! enum_exists($enumClass) || ! is_subclass_of($enumClass, BackedEnum::class)) {
                return null;
            }

            $props = $component->schemaProps($request);
            $labels = $props['labels'] ?? [];
            $options = [];

            foreach ($enumClass::cases() as $case) {
                $val = (string) $case->value;
                $label = isset($labels[$case->value])
                    ? (string) $labels[$case->value]
                    : (method_exists($case, 'label') ? (string) $case->label() : Str::headline($case->name));

                $options[] = [
                    'value' => $val,
                    'label' => $label,
                ];
            }

            if ($options === []) {
                return null;
            }

            return self::makeFromValueLabelPairs($column->getKey(), $sheetName, $options);
        }

        return null;
    }

    /**
     * @param  list<array{value: string, label: string, tone?: string}>  $options
     */
    private static function makeFromValueLabelPairs(string $columnKey, string $sheetName, array $options): self
    {
        $hasDistinctLabels = false;

        foreach ($options as $option) {
            if ((string) $option['value'] !== (string) $option['label']) {
                $hasDistinctLabels = true;

                break;
            }
        }

        if (! $hasDistinctLabels) {
            return self::make(
                columnKey: $columnKey,
                sheetName: $sheetName,
                options: array_values(array_map(static fn (array $opt): string => (string) $opt['value'], $options)),
            );
        }

        return self::make(
            columnKey: $columnKey,
            sheetName: $sheetName,
            options: $options,
        );
    }

    private static function sanitizeCell(mixed $value): string|int|float|bool|null
    {
        if ($value === null || is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }

        if ($value instanceof BackedEnum) {
            $backed = $value->value;

            return is_int($backed) ? $backed : CsvExportDriver::sanitizeFormula((string) $backed);
        }

        if ($value instanceof UnitEnum) {
            return CsvExportDriver::sanitizeFormula($value->name);
        }

        $str = is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR);

        return CsvExportDriver::sanitizeFormula($str);
    }

    private static function extractDisplayString(mixed $value): ?string
    {
        if ($value instanceof BackedEnum) {
            $str = (string) $value->value;

            return $str !== '' ? $str : null;
        }

        if ($value instanceof UnitEnum) {
            return $value->name !== '' ? $value->name : null;
        }

        if (is_scalar($value) && ! is_bool($value)) {
            $str = (string) $value;

            return $str !== '' ? $str : null;
        }

        return null;
    }
}
