<?php

declare(strict_types=1);

namespace Tabula\Views\Modes;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Charts\ChartCrossFilterResolver;
use Tabula\Enums\PivotCalculation;
use Tabula\Filters\Filter;
use Tabula\Grouping\RowGroup;
use Tabula\Pivot\PivotDimension;
use Tabula\Pivot\PivotMeasure;
use Tabula\Query\TableQueryEngine;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Interactive cross-tab / pivot table layout mode ("tabula:view-pivot") with bounded dimensions,
 * measures, percentage calculations, totals, and drill-through bindings back to table mode.
 */
class PivotView extends TableViewMode
{
    /** @var list<PivotDimension> */
    protected array $sharedDimensions = [];

    /** @var list<PivotDimension> */
    protected array $rowDimensions = [];

    /** @var list<PivotDimension> */
    protected array $columnDimensions = [];

    /** @var list<string> */
    protected array $defaultRows = [];

    /** @var list<string> */
    protected array $defaultColumns = [];

    /** @var list<PivotMeasure> */
    protected array $measures = [];

    /** @var list<string> */
    protected array $defaultMeasures = [];

    /** @var list<PivotCalculation> */
    protected array $allowedCalculations = [
        PivotCalculation::Value,
        PivotCalculation::PercentOfRow,
        PivotCalculation::PercentOfColumn,
        PivotCalculation::PercentOfGrandTotal,
    ];

    protected PivotCalculation $defaultCalculation = PivotCalculation::Value;

    protected bool $showRowTotals = true;

    protected bool $showColumnTotals = true;

    protected bool $showGrandTotal = true;

    protected bool $allowDrillThrough = true;

    protected bool $allowInEmbeds = false;

    protected ?int $maxRowDimensions = null;

    protected ?int $maxColumnDimensions = null;

    protected ?int $maxMeasures = null;

    protected ?int $maxRows = null;

    protected ?int $maxColumns = null;

    protected ?int $maxCells = null;

    public static function make(): static
    {
        return new static;
    }

    public function key(): string
    {
        return 'pivot';
    }

    public function label(): string
    {
        return 'Pivot';
    }

    public function component(): string
    {
        return 'tabula:view-pivot';
    }

    public function icon(): ?string
    {
        return $this->customIcon ?? 'pivot';
    }

    public function viewType(): string
    {
        return 'pivot';
    }

    /**
     * @param  list<PivotDimension|RowGroup>  $dimensions
     */
    public function dimensions(array $dimensions): static
    {
        $this->sharedDimensions = $this->normalizeDimensions($dimensions);

        return $this;
    }

    /**
     * @param  list<PivotDimension|RowGroup>  $dimensions
     */
    public function rowDimensions(array $dimensions): static
    {
        $this->rowDimensions = $this->normalizeDimensions($dimensions);

        return $this;
    }

    /**
     * @param  list<PivotDimension|RowGroup>  $dimensions
     */
    public function columnDimensions(array $dimensions): static
    {
        $this->columnDimensions = $this->normalizeDimensions($dimensions);

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function defaultRows(array $keys): static
    {
        $this->defaultRows = $this->normalizeKeyList($keys);

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function defaultColumns(array $keys): static
    {
        $this->defaultColumns = $this->normalizeKeyList($keys);

        return $this;
    }

    /**
     * @param  list<PivotMeasure>  $measures
     */
    public function measures(array $measures): static
    {
        $normalized = [];

        foreach ($measures as $measure) {
            if (! $measure instanceof PivotMeasure) {
                throw new InvalidArgumentException(sprintf(
                    'PivotView measures must be instances of %s.',
                    PivotMeasure::class,
                ));
            }

            $normalized[] = $measure;
        }

        $this->measures = $normalized;

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function defaultMeasures(array $keys): static
    {
        $this->defaultMeasures = $this->normalizeKeyList($keys);

        return $this;
    }

    /**
     * @param  list<PivotCalculation|string>  $calculations
     */
    public function allowCalculations(array $calculations): static
    {
        $normalized = [];
        $seen = [];

        foreach ($calculations as $entry) {
            $calc = $entry instanceof PivotCalculation
                ? $entry
                : PivotCalculation::from($entry);

            if (! isset($seen[$calc->value])) {
                $seen[$calc->value] = true;
                $normalized[] = $calc;
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('PivotView allowCalculations() requires at least one calculation mode.');
        }

        $this->allowedCalculations = $normalized;

        if (! in_array($this->defaultCalculation, $this->allowedCalculations, true)) {
            $this->defaultCalculation = $this->allowedCalculations[0];
        }

        return $this;
    }

    public function defaultCalculation(PivotCalculation|string $calculation): static
    {
        $this->defaultCalculation = $calculation instanceof PivotCalculation
            ? $calculation
            : PivotCalculation::from($calculation);

        return $this;
    }

    public function showRowTotals(bool $show = true): static
    {
        $this->showRowTotals = $show;

        return $this;
    }

    public function showColumnTotals(bool $show = true): static
    {
        $this->showColumnTotals = $show;

        return $this;
    }

    public function showGrandTotal(bool $show = true): static
    {
        $this->showGrandTotal = $show;

        return $this;
    }

    public function allowDrillThrough(bool $allow = true): static
    {
        $this->allowDrillThrough = $allow;

        return $this;
    }

    public function allowInEmbeds(bool $allow = false): static
    {
        $this->allowInEmbeds = $allow;

        return $this;
    }

    public function maxRowDimensions(int $max): static
    {
        $this->maxRowDimensions = max(1, $max);

        return $this;
    }

    public function maxColumnDimensions(int $max): static
    {
        $this->maxColumnDimensions = max(1, $max);

        return $this;
    }

    public function maxMeasures(int $max): static
    {
        $this->maxMeasures = max(1, $max);

        return $this;
    }

    public function maxRows(int $max): static
    {
        $this->maxRows = max(1, $max);

        return $this;
    }

    public function maxColumns(int $max): static
    {
        $this->maxColumns = max(1, $max);

        return $this;
    }

    public function maxCells(int $max): static
    {
        $this->maxCells = max(1, $max);

        return $this;
    }

    public function showsRowTotals(): bool
    {
        return $this->showRowTotals;
    }

    public function showsColumnTotals(): bool
    {
        return $this->showColumnTotals;
    }

    public function showsGrandTotal(): bool
    {
        return $this->showGrandTotal;
    }

    public function allowsDrillThrough(): bool
    {
        return $this->allowDrillThrough;
    }

    public function allowsInEmbeds(): bool
    {
        return $this->allowInEmbeds;
    }

    /**
     * @return list<string>
     */
    public function getDefaultRows(): array
    {
        return $this->defaultRows;
    }

    /**
     * @return list<string>
     */
    public function getDefaultColumns(): array
    {
        return $this->defaultColumns;
    }

    /**
     * @return list<string>
     */
    public function getDefaultMeasures(): array
    {
        return $this->defaultMeasures;
    }

    /**
     * @return list<PivotCalculation>
     */
    public function getAllowedCalculations(): array
    {
        return $this->allowedCalculations;
    }

    public function getDefaultCalculation(): PivotCalculation
    {
        if (in_array($this->defaultCalculation, $this->allowedCalculations, true)) {
            return $this->defaultCalculation;
        }

        return $this->allowedCalculations[0];
    }

    public function getEffectiveMaxRowDimensions(): int
    {
        return $this->resolveBoundedLimit(
            $this->maxRowDimensions,
            'tabula.pivot.max_row_dimensions',
            3,
            'tabula.pivot.hard_max_row_dimensions',
            3,
        );
    }

    public function getEffectiveMaxColumnDimensions(): int
    {
        return $this->resolveBoundedLimit(
            $this->maxColumnDimensions,
            'tabula.pivot.max_col_dimensions',
            2,
            'tabula.pivot.hard_max_col_dimensions',
            2,
        );
    }

    public function getEffectiveMaxMeasures(): int
    {
        return $this->resolveBoundedLimit(
            $this->maxMeasures,
            'tabula.pivot.max_measures',
            4,
            'tabula.pivot.hard_max_measures',
            6,
        );
    }

    public function getEffectiveMaxRows(): int
    {
        return $this->resolveBoundedLimit(
            $this->maxRows,
            'tabula.pivot.max_rows',
            200,
            'tabula.pivot.hard_max_rows',
            500,
        );
    }

    public function getEffectiveMaxColumns(): int
    {
        return $this->resolveBoundedLimit(
            $this->maxColumns,
            'tabula.pivot.max_columns',
            50,
            'tabula.pivot.hard_max_columns',
            100,
        );
    }

    public function getEffectiveMaxCells(): int
    {
        return $this->resolveBoundedLimit(
            $this->maxCells,
            'tabula.pivot.max_cells',
            10000,
            'tabula.pivot.hard_max_cells',
            25000,
        );
    }

    /**
     * @return array{
     *     row: array<string, PivotDimension>,
     *     col: array<string, PivotDimension>,
     *     all: array<string, PivotDimension>,
     *     axes: array<string, list<'row'|'col'>>,
     * }
     */
    public function resolveAuthorizedDimensions(
        Request $request,
        ?TableBuilder $builder = null,
        bool $stripSensitiveForEmbed = false,
    ): array {
        $sensitiveTargets = $builder !== null
            ? TableQueryEngine::resolveSensitiveColumnTargets($builder, $stripSensitiveForEmbed)
            : ['keys' => [], 'attributes' => []];

        $row = [];
        $col = [];
        $all = [];
        $axes = [];

        $register = function (PivotDimension $dim, bool $allowRow, bool $allowCol) use (
            $request,
            $sensitiveTargets,
            &$row,
            &$col,
            &$all,
            &$axes,
        ): void {
            if (! $dim->isAuthorized($request) || $this->isDimensionSensitive($dim, $sensitiveTargets)) {
                return;
            }

            $key = $dim->getKey();
            $all[$key] = $dim;
            $axes[$key] ??= [];

            if ($allowRow) {
                $row[$key] = $dim;

                if (! in_array('row', $axes[$key], true)) {
                    $axes[$key][] = 'row';
                }
            }

            if ($allowCol) {
                $col[$key] = $dim;

                if (! in_array('col', $axes[$key], true)) {
                    $axes[$key][] = 'col';
                }
            }
        };

        foreach ($this->sharedDimensions as $dim) {
            $register($dim, true, true);
        }

        foreach ($this->rowDimensions as $dim) {
            $register($dim, true, false);
        }

        foreach ($this->columnDimensions as $dim) {
            $register($dim, false, true);
        }

        return [
            'row' => $row,
            'col' => $col,
            'all' => $all,
            'axes' => $axes,
        ];
    }

    /**
     * @return array<string, PivotDimension>
     */
    public function resolveAuthorizedRowDimensions(
        Request $request,
        ?TableBuilder $builder = null,
        bool $stripSensitiveForEmbed = false,
    ): array {
        return $this->resolveAuthorizedDimensions($request, $builder, $stripSensitiveForEmbed)['row'];
    }

    /**
     * @return array<string, PivotDimension>
     */
    public function resolveAuthorizedColumnDimensions(
        Request $request,
        ?TableBuilder $builder = null,
        bool $stripSensitiveForEmbed = false,
    ): array {
        return $this->resolveAuthorizedDimensions($request, $builder, $stripSensitiveForEmbed)['col'];
    }

    /**
     * @return array<string, PivotMeasure>
     */
    public function resolveAuthorizedMeasures(
        Request $request,
        ?TableBuilder $builder = null,
        bool $stripSensitiveForEmbed = false,
    ): array {
        $sensitiveTargets = $builder !== null
            ? TableQueryEngine::resolveSensitiveColumnTargets($builder, $stripSensitiveForEmbed)
            : ['keys' => [], 'attributes' => []];

        $authorized = [];

        foreach ($this->measures as $measure) {
            if (! $measure->isAuthorized($request) || $this->isMeasureSensitive($measure, $sensitiveTargets)) {
                continue;
            }

            $authorized[$measure->getKey()] = $measure;
        }

        return $authorized;
    }

    /**
     * @param  array<string, PivotDimension>  $authorizedRowDims
     * @param  array<string, PivotDimension>  $authorizedColDims
     * @param  array<string, PivotMeasure>  $authorizedMeasures
     * @return array{rows: list<string>, cols: list<string>, measures: list<string>, calculation: PivotCalculation}
     */
    public function resolveEffectiveDefaults(
        array $authorizedRowDims,
        array $authorizedColDims,
        array $authorizedMeasures,
    ): array {
        $rows = array_slice(
            array_values(array_unique(array_filter(
                $this->defaultRows,
                static fn (string $key): bool => isset($authorizedRowDims[$key]),
            ))),
            0,
            $this->getEffectiveMaxRowDimensions(),
        );

        $rowSet = array_flip($rows);
        $cols = array_slice(
            array_values(array_unique(array_filter(
                $this->defaultColumns,
                static fn (string $key): bool => isset($authorizedColDims[$key]) && ! isset($rowSet[$key]),
            ))),
            0,
            $this->getEffectiveMaxColumnDimensions(),
        );

        $measures = array_slice(
            array_values(array_unique(array_filter(
                $this->defaultMeasures,
                static fn (string $key): bool => isset($authorizedMeasures[$key]),
            ))),
            0,
            $this->getEffectiveMaxMeasures(),
        );

        if ($measures === [] && $authorizedMeasures !== []) {
            $measures = [(string) array_key_first($authorizedMeasures)];
        }

        return [
            'rows' => $rows,
            'cols' => $cols,
            'measures' => $measures,
            'calculation' => $this->getDefaultCalculation(),
        ];
    }

    /**
     * @param  list<string>  $allowedMeasureKeys
     */
    public static function isValidSortBy(string $value, array $allowedMeasureKeys): bool
    {
        if ($value === 'label') {
            return true;
        }

        if (str_starts_with($value, 'total:')) {
            $measureKey = substr($value, 6);

            return $measureKey !== '' && in_array($measureKey, $allowedMeasureKeys, true);
        }

        if (str_starts_with($value, 'col:')) {
            $rest = substr($value, 4);
            $lastColon = strrpos($rest, ':');

            if ($lastColon === false || $lastColon === 0) {
                return false;
            }

            $colPath = substr($rest, 0, $lastColon);
            $measureKey = substr($rest, $lastColon + 1);

            if ($colPath === '' || preg_match('/[\x00-\x1F\x7F]/', $colPath) === 1) {
                return false;
            }

            return $measureKey !== '' && in_array($measureKey, $allowedMeasureKeys, true);
        }

        return false;
    }

    public function viewOptionValidationRules(TableBuilder $builder, Request $request): array
    {
        $dimensions = $this->resolveAuthorizedDimensions($request, $builder);
        $allowedRowDimKeys = array_keys($dimensions['row']);
        $allowedColDimKeys = array_keys($dimensions['col']);
        $allowedMeasureKeys = array_keys($this->resolveAuthorizedMeasures($request, $builder));
        $allowedCalcs = array_map(
            static fn (PivotCalculation $calc): string => $calc->value,
            $this->getAllowedCalculations(),
        );

        return [
            'rows' => ['nullable', 'array', 'max:'.$this->getEffectiveMaxRowDimensions()],
            'rows.*' => ['string', 'distinct', Rule::in($allowedRowDimKeys)],
            'cols' => [
                'nullable',
                'array',
                'max:'.$this->getEffectiveMaxColumnDimensions(),
                new class($request) implements DataAwareRule, ValidationRule
                {
                    /** @var array<string, mixed> */
                    private array $data = [];

                    public function __construct(private readonly Request $request) {}

                    /**
                     * @param  array<string, mixed>  $data
                     */
                    public function setData(array $data): static
                    {
                        $this->data = $data;

                        return $this;
                    }

                    public function validate(string $attribute, mixed $value, Closure $fail): void
                    {
                        if (! is_array($value) || $value === []) {
                            return;
                        }

                        $rawRows = array_key_exists('view_options', $this->data)
                            && is_array($this->data['view_options'])
                            && array_key_exists('rows', $this->data['view_options'])
                            ? $this->data['view_options']['rows']
                            : (array_key_exists('rows', $this->data)
                                ? $this->data['rows']
                                : $this->request->input('view_options.rows'));
                        $rowKeys = PivotView::extractRequestKeyList($rawRows);

                        if ($rowKeys === []) {
                            return;
                        }

                        $rowSet = array_flip($rowKeys);

                        foreach ($value as $colKey) {
                            if (! is_string($colKey) && ! is_int($colKey)) {
                                continue;
                            }

                            $strCol = (string) $colKey;

                            if (isset($rowSet[$strCol])) {
                                $fail("Dimension [{$strCol}] cannot appear in both rows and columns.");

                                return;
                            }
                        }
                    }
                },
            ],
            'cols.*' => ['string', 'distinct', Rule::in($allowedColDimKeys)],
            'measures' => ['nullable', 'array', 'min:1', 'max:'.$this->getEffectiveMaxMeasures()],
            'measures.*' => ['string', 'distinct', Rule::in($allowedMeasureKeys)],
            'calc' => ['nullable', 'string', Rule::in($allowedCalcs)],
            'sort_by' => [
                'nullable',
                'string',
                'max:255',
                static function (string $attribute, mixed $value, Closure $fail) use ($allowedMeasureKeys): void {
                    if (! is_string($value) || $value === '') {
                        return;
                    }

                    if (! self::isValidSortBy($value, $allowedMeasureKeys)) {
                        $fail("The selected pivot sort target [{$value}] is invalid.");
                    }
                },
            ],
            'sort_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ];
    }

    public function aiViewMetadata(
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        $limit = max(1, $maxEnumOptions);
        $dimensions = $this->resolveAuthorizedDimensions($request);
        $safeDims = [];
        $safeDimKeys = [];

        foreach ($dimensions['all'] as $key => $dim) {
            if ($this->isColumnSensitiveOrHidden($key, $sensitivityContext)
                || $this->isColumnSensitiveOrHidden($dim->getColumn(), $sensitivityContext)
                || $this->isColumnSensitiveOrHidden($dim->getJsonPath(), $sensitivityContext)) {
                continue;
            }

            $safeDimKeys[$key] = true;

            if (count($safeDims) < $limit) {
                $safeDims[] = [
                    'key' => $key,
                    'label' => $dim->getLabel(),
                    'axes' => $dimensions['axes'][$key],
                    'date_bucket' => $dim->getDateBucket()?->value,
                ];
            }
        }

        $authorizedMeasures = $this->resolveAuthorizedMeasures($request);
        $safeMeasures = [];
        $safeMeasureKeys = [];

        foreach ($authorizedMeasures as $key => $measure) {
            if ($this->isColumnSensitiveOrHidden($key, $sensitivityContext)
                || $this->isColumnSensitiveOrHidden($measure->getColumn(), $sensitivityContext)
                || $this->isColumnSensitiveOrHidden($measure->getJsonPath(), $sensitivityContext)
                || $this->isColumnSensitiveOrHidden($measure->getCurrencyColumn(), $sensitivityContext)) {
                continue;
            }

            $safeMeasureKeys[$key] = true;

            if (count($safeMeasures) < $limit) {
                $safeMeasures[] = $measure->toSchema();
            }
        }

        $allowedCalcs = array_map(
            static fn (PivotCalculation $calc): string => $calc->value,
            $this->getAllowedCalculations(),
        );

        return [
            'dimensions' => $safeDims,
            'measures' => $safeMeasures,
            'allowed_calculations' => $allowedCalcs,
            'default_calculation' => $this->getDefaultCalculation()->value,
            'default_rows' => array_values(array_filter(
                $this->defaultRows,
                static fn (string $k): bool => isset($safeDimKeys[$k]) && in_array('row', $dimensions['axes'][$k] ?? [], true),
            )),
            'default_cols' => array_values(array_filter(
                $this->defaultColumns,
                static fn (string $k): bool => isset($safeDimKeys[$k]) && in_array('col', $dimensions['axes'][$k] ?? [], true),
            )),
            'default_measures' => array_values(array_filter(
                $this->defaultMeasures,
                static fn (string $k): bool => isset($safeMeasureKeys[$k]),
            )),
            'max_row_dimensions' => $this->getEffectiveMaxRowDimensions(),
            'max_col_dimensions' => $this->getEffectiveMaxColumnDimensions(),
            'max_measures' => $this->getEffectiveMaxMeasures(),
        ];
    }

    public function aiViewOptionSchema(
        TableBuilder $builder,
        Request $request,
        array $sensitivityContext,
        int $maxEnumOptions = 50,
    ): array {
        $limit = max(1, $maxEnumOptions);
        $dimensions = $this->resolveAuthorizedDimensions($request, $builder, stripSensitiveForEmbed: true);

        $filterSafeDimKeys = fn (array $pool): array => array_slice(
            array_values(array_keys(array_filter(
                $pool,
                fn (PivotDimension $dim, string $key): bool => ! $this->isColumnSensitiveOrHidden($key, $sensitivityContext)
                    && ! $this->isColumnSensitiveOrHidden($dim->getColumn(), $sensitivityContext)
                    && ! $this->isColumnSensitiveOrHidden($dim->getJsonPath(), $sensitivityContext),
                ARRAY_FILTER_USE_BOTH,
            ))),
            0,
            $limit,
        );

        $safeRowKeys = $filterSafeDimKeys($dimensions['row']);
        $safeColKeys = $filterSafeDimKeys($dimensions['col']);

        $authorizedMeasures = $this->resolveAuthorizedMeasures($request, $builder, stripSensitiveForEmbed: true);
        $safeMeasureKeys = array_slice(
            array_values(array_keys(array_filter(
                $authorizedMeasures,
                fn (PivotMeasure $measure, string $key): bool => ! $this->isColumnSensitiveOrHidden($key, $sensitivityContext)
                    && ! $this->isColumnSensitiveOrHidden($measure->getColumn(), $sensitivityContext)
                    && ! $this->isColumnSensitiveOrHidden($measure->getJsonPath(), $sensitivityContext)
                    && ! $this->isColumnSensitiveOrHidden($measure->getCurrencyColumn(), $sensitivityContext),
                ARRAY_FILTER_USE_BOTH,
            ))),
            0,
            $limit,
        );

        $schemas = [];

        if ($safeRowKeys !== []) {
            $schemas['rows'] = [
                'type' => ['array', 'null'],
                'maxItems' => $this->getEffectiveMaxRowDimensions(),
                'uniqueItems' => true,
                'items' => ['type' => 'string', 'enum' => $safeRowKeys],
                'description' => 'Ordered dimension keys for PivotView rows.',
            ];
        }

        if ($safeColKeys !== []) {
            $schemas['cols'] = [
                'type' => ['array', 'null'],
                'maxItems' => $this->getEffectiveMaxColumnDimensions(),
                'uniqueItems' => true,
                'items' => ['type' => 'string', 'enum' => $safeColKeys],
                'description' => 'Ordered dimension keys for PivotView columns (disjoint from rows).',
            ];
        }

        if ($safeMeasureKeys !== []) {
            $schemas['measures'] = [
                'type' => ['array', 'null'],
                'minItems' => 1,
                'maxItems' => $this->getEffectiveMaxMeasures(),
                'uniqueItems' => true,
                'items' => ['type' => 'string', 'enum' => $safeMeasureKeys],
                'description' => 'Measure keys aggregated in each PivotView cell.',
            ];
        }

        $allowedCalcs = array_map(
            static fn (PivotCalculation $calc): string => $calc->value,
            $this->getAllowedCalculations(),
        );

        $schemas['calc'] = [
            'type' => ['string', 'null'],
            'enum' => [...$allowedCalcs, null],
            'description' => 'Display calculation mode for PivotView cells.',
        ];
        $schemas['sort_by'] = [
            'type' => ['string', 'null'],
            'maxLength' => 255,
            'description' => 'Sort target: label, total:<measure>, or col:<colPath>:<measure>.',
        ];
        $schemas['sort_dir'] = [
            'type' => ['string', 'null'],
            'enum' => ['asc', 'desc', null],
            'description' => 'Sort direction for PivotView row groups.',
        ];

        return $schemas;
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    protected function resolveSchemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        return $this->schemaProps($request, $table, $config);
    }

    /**
     * @param  AbstractTable<mixed>|null  $table
     * @return array<string, mixed>
     */
    public function schemaProps(
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
        ?string $endpoint = null,
        ?TableBuilder $builder = null,
    ): array {
        $stripSensitiveForEmbed = $endpoint === 'embed'
            && ($config === null || $config->shouldEmbedStripSensitiveColumns());

        $resolvedBuilder = $builder ?? ($table !== null && $config !== null ? TableBuilder::resolve($table, $config, $request) : null);
        $sensitiveAttributes = $stripSensitiveForEmbed && $resolvedBuilder !== null
            ? TableQueryEngine::resolveSensitiveColumnTargets($resolvedBuilder, true)['attributes']
            : [];

        $visibleFilters = $resolvedBuilder !== null
            ? array_values(array_filter(
                $resolvedBuilder->filters(),
                static fn (Filter $filter): bool => $filter->isVisible($request),
            ))
            : [];

        $dimensions = $this->resolveAuthorizedDimensions($request, $resolvedBuilder, $stripSensitiveForEmbed);
        $measures = $this->resolveAuthorizedMeasures($request, $resolvedBuilder, $stripSensitiveForEmbed);
        $defaults = $this->resolveEffectiveDefaults($dimensions['row'], $dimensions['col'], $measures);

        $dimensionSchemas = [];

        foreach ($dimensions['all'] as $key => $dimension) {
            $drillThrough = $this->allowDrillThrough && $visibleFilters !== []
                ? ChartCrossFilterResolver::resolveBindingForTarget(
                    column: $dimension->getColumn(),
                    jsonPath: $dimension->getJsonPath(),
                    dateBucket: $dimension->getDateBucket(),
                    explicitFilterKey: $dimension->getFilterKey(),
                    visibleFilters: $visibleFilters,
                    stripSensitiveForEmbed: $stripSensitiveForEmbed,
                    sensitiveAttributes: $sensitiveAttributes,
                )
                : null;

            $dimensionSchemas[] = $dimension->toSchema($dimensions['axes'][$key], $drillThrough);
        }

        $measureSchemas = [];

        foreach ($measures as $measure) {
            $measureSchemas[] = $measure->toSchema();
        }

        return [
            'dimensions' => $dimensionSchemas,
            'measures' => $measureSchemas,
            'default_rows' => $defaults['rows'],
            'default_cols' => $defaults['cols'],
            'default_measures' => $defaults['measures'],
            'allowed_calculations' => array_map(
                static fn (PivotCalculation $calc): string => $calc->value,
                $this->getAllowedCalculations(),
            ),
            'default_calculation' => $defaults['calculation']->value,
            'show_row_totals' => $this->showRowTotals,
            'show_col_totals' => $this->showColumnTotals,
            'show_grand_total' => $this->showGrandTotal,
            'allow_drill_through' => $this->allowDrillThrough,
            'max_row_dimensions' => $this->getEffectiveMaxRowDimensions(),
            'max_col_dimensions' => $this->getEffectiveMaxColumnDimensions(),
            'max_measures' => $this->getEffectiveMaxMeasures(),
            'max_rows' => $this->getEffectiveMaxRows(),
            'max_columns' => $this->getEffectiveMaxColumns(),
            'max_cells' => $this->getEffectiveMaxCells(),
        ];
    }

    /**
     * @param  array{keys: array<string, true>, attributes: array<string, true>}  $sensitiveTargets
     */
    private function isDimensionSensitive(PivotDimension $dimension, array $sensitiveTargets): bool
    {
        if ($sensitiveTargets['keys'] === [] && $sensitiveTargets['attributes'] === []) {
            return false;
        }

        return isset($sensitiveTargets['keys'][$dimension->getKey()])
            || TableQueryEngine::matchesSensitiveTarget($dimension->getKey(), $sensitiveTargets['attributes'])
            || TableQueryEngine::matchesSensitiveTarget($dimension->getColumn(), $sensitiveTargets['attributes'])
            || TableQueryEngine::matchesSensitiveTarget($dimension->getJsonPath(), $sensitiveTargets['attributes']);
    }

    /**
     * @param  array{keys: array<string, true>, attributes: array<string, true>}  $sensitiveTargets
     */
    private function isMeasureSensitive(PivotMeasure $measure, array $sensitiveTargets): bool
    {
        if ($sensitiveTargets['keys'] === [] && $sensitiveTargets['attributes'] === []) {
            return false;
        }

        return isset($sensitiveTargets['keys'][$measure->getKey()])
            || TableQueryEngine::matchesSensitiveTarget($measure->getKey(), $sensitiveTargets['attributes'])
            || TableQueryEngine::matchesSensitiveTarget($measure->getColumn(), $sensitiveTargets['attributes'])
            || TableQueryEngine::matchesSensitiveTarget($measure->getJsonPath(), $sensitiveTargets['attributes'])
            || TableQueryEngine::matchesSensitiveTarget($measure->getCurrencyColumn(), $sensitiveTargets['attributes']);
    }

    /**
     * @param  list<PivotDimension|RowGroup>  $dimensions
     * @return list<PivotDimension>
     */
    private function normalizeDimensions(array $dimensions): array
    {
        $normalized = [];

        foreach ($dimensions as $dimension) {
            if ($dimension instanceof PivotDimension) {
                $normalized[] = $dimension;

                continue;
            }

            if ($dimension instanceof RowGroup) {
                $normalized[] = PivotDimension::fromRowGroup($dimension);

                continue;
            }

            throw new InvalidArgumentException(sprintf(
                'PivotView dimensions must be instances of %s or %s.',
                PivotDimension::class,
                RowGroup::class,
            ));
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function normalizeKeyList(array $keys): array
    {
        $normalized = [];
        $seen = [];

        foreach ($keys as $key) {
            $strKey = trim((string) $key);

            if ($strKey === '' || isset($seen[$strKey])) {
                continue;
            }

            $seen[$strKey] = true;
            $normalized[] = $strKey;
        }

        return $normalized;
    }

    private function resolveBoundedLimit(
        ?int $override,
        string $defaultConfigKey,
        int $fallbackDefault,
        string $hardMaxConfigKey,
        int $fallbackHardMax,
    ): int {
        $hardMax = ContainerConfig::int($hardMaxConfigKey, $fallbackHardMax, min: 1);
        $target = $override ?? ContainerConfig::int($defaultConfigKey, $fallbackDefault, min: 1);

        return max(1, min($target, $hardMax));
    }

    /**
     * @return list<string>
     */
    public static function extractRequestKeyList(mixed $raw): array
    {
        if (is_array($raw)) {
            $keys = [];

            foreach ($raw as $item) {
                if (! is_string($item) && ! is_int($item)) {
                    continue;
                }

                $trimmed = trim((string) $item);

                if ($trimmed !== '') {
                    $keys[] = $trimmed;
                }
            }

            return $keys;
        }

        if (is_string($raw) && $raw !== '') {
            return array_values(array_filter(
                array_map('trim', explode(',', $raw)),
                static fn (string $k): bool => $k !== '',
            ));
        }

        return [];
    }
}
