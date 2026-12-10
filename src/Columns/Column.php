<?php

declare(strict_types=1);

namespace Tabula\Columns;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Macroable;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use Tabula\AbstractTable;
use Tabula\Comparison\ColumnComparisonRule;
use Tabula\Components\CellComponent;
use Tabula\Components\Cells\ActionButtonCell;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\Cells\AvatarCell;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\SelectCell;
use Tabula\Components\Cells\TagListCell;
use Tabula\Components\Cells\TextCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\CustomCell;
use Tabula\Enums\Alignment;
use Tabula\Enums\ComparisonFormat;
use Tabula\Enums\ComparisonPolarity;
use Tabula\Enums\NullsPosition;
use Tabula\Enums\PinPosition;
use Tabula\Enums\RedactionStrategy;
use Tabula\Enums\WrapMode;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Enums\ZeroBaselineBehavior;
use Tabula\Exceptions\InvalidEditableColumnException;
use Tabula\Exports\ExportValueExtractor;
use Tabula\Exports\XlsxChildSheet;
use Tabula\Exports\XlsxMatrixConfig;
use Tabula\Exports\XlsxSlotConfig;
use Tabula\Summaries\Summarizer;
use Tabula\Support\Bcp47Locale;
use Tabula\Support\FriendlyValidationMessages;
use Tabula\Support\JsonPathSql;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableConfig;
use Traversable;

/**
 * Base declarative table column definition and schema serializer.
 *
 * @template TRow of mixed = \Illuminate\Database\Eloquent\Model
 */
class Column
{
    use Macroable;

    protected string $key;

    protected string $label;

    protected string $attribute;

    protected ?string $jsonPath = null;

    protected ?string $dotJsonPath = null;

    /** @var array<string, int>|null */
    private static ?array $softDeleteMethods = null;

    /** @var array<string, bool> */
    private static array $safeRelationReflectionCache = [];

    /** @var CellComponent<TRow> */
    protected CellComponent $component;

    protected ?Closure $valueResolver = null;

    protected ?Closure $cellToneResolver = null;

    protected ?Closure $cellTooltipResolver = null;

    /** @var list<array{kind: string, operator: string, value: mixed, tone: string, tooltip: string|null, days?: int}> */
    protected array $highlightRules = [];

    /** @var list<string> */
    protected array $selectColumns = [];

    /** @var list<string> */
    protected array $eagerLoads = [];

    /** @var array<string, array<class-string<Model>, list<string>|string>> */
    protected array $morphEagerLoads = [];

    protected bool|Closure $sortable = false;

    protected ?NullsPosition $nulls = null;

    protected mixed $coalesce = null;

    protected bool $hasCoalesce = false;

    protected bool $isDefaultSort = false;

    protected string $defaultSortDirection = 'asc';

    protected int $defaultSortPriority = 0;

    protected bool|Closure $searchable = false;

    protected ?string $description = null;

    protected ?string $unit = null;

    protected bool $dynamic = false;

    protected Alignment $align = Alignment::Left;

    protected bool $toggleable = true;

    protected bool $hiddenByDefault = false;

    protected bool $pinnable = true;

    protected ?PinPosition $defaultPin = null;

    protected bool $resizable = true;

    protected WrapMode $wrap = WrapMode::Truncate;

    protected ?string $width = null;

    protected ?string $minWidth = null;

    protected ?string $maxWidth = null;

    protected bool|Closure $visible = true;

    protected bool $exportable = true;

    protected ?Closure $exportFormatter = null;

    protected string $exportSeparator = ', ';

    protected ?XlsxMultiSelectMode $exportMultiSelectMode = null;

    protected ?XlsxSlotConfig $exportSlotConfig = null;

    protected ?XlsxMatrixConfig $exportMatrixConfig = null;

    protected ?XlsxChildSheet $exportChildSheet = null;

    /** @var array{relation_path: string, parent_attr: string, child_attr: string, path_delimiter: string}|null */
    protected ?array $exportHierarchyConfig = null;

    protected bool $sensitive = false;

    protected ?string $sensitivityCategory = null;

    protected RedactionStrategy|Closure|null $exportRedaction = null;

    /** @var array<string, mixed> */
    protected array $meta = [];

    /** @var list<Summarizer> */
    protected array $summarizers = [];

    protected bool $unindexedOk = false;

    protected bool $mobilePrimary = false;

    protected bool $mobileBadge = false;

    protected bool $mobileHidden = false;

    protected ?int $priority = null;

    protected ?bool $conditionallyFormattable = null;

    protected ?string $aiUnit = null;

    protected ?string $aiUnitNote = null;

    protected ?int $aiMinorUnitScale = null;

    protected ?string $aiCurrencyCode = null;

    protected bool $allowAiValueHints = false;

    protected ?ColumnComparisonRule $comparisonRule = null;

    protected bool $comparisonExcluded = false;

    final protected function __construct(string $key, ?string $label = null)
    {
        $this->key = $key;
        $this->label = $label ?? Str::headline($key);
        $this->attribute = $key;
        $this->component = TextCell::make();

        $this->setUp();
        $this->component->withColumnLabel($this->label);
    }

    public static function make(string $key, ?string $label = null): static
    {
        return new static($key, $label);
    }

    protected function setUp(): void {}

    /**
     * @param  CellComponent<TRow>  $component
     */
    public function component(CellComponent $component): static
    {
        if ($component instanceof MaskedTextCell && $this->conditionallyFormattable === true) {
            throw new InvalidArgumentException("MaskedTextCell column [{$this->key}] cannot be opted into conditional formatting.");
        }

        if ($component instanceof AttachmentCell && $this->conditionallyFormattable === true) {
            throw new InvalidArgumentException("AttachmentCell column [{$this->key}] cannot be opted into conditional formatting.");
        }

        if ($component instanceof MaskedTextCell && $this->comparisonRule !== null && $this->comparisonRule->isEnabled()) {
            throw new InvalidArgumentException("MaskedTextCell column [{$this->key}] cannot be opted into period comparisons.");
        }

        $this->component = $component;
        $this->component->withColumnLabel($this->label);

        return $this;
    }

    public function attribute(string $column): static
    {
        $this->attribute = $column;

        return $this;
    }

    public function jsonPath(string $path): static
    {
        $normalized = JsonPathSql::toEloquentAttribute($path);
        $this->jsonPath = $normalized;
        $this->dotJsonPath = str_replace('->', '.', $normalized);
        $this->attribute = $normalized;

        return $this;
    }

    public function value(Closure $resolver): static
    {
        $this->valueResolver = $resolver;

        return $this;
    }

    public function cellTone(Closure $resolver): static
    {
        $this->cellToneResolver = $resolver;

        return $this;
    }

    public function cellTooltip(Closure $resolver): static
    {
        $this->cellTooltipResolver = $resolver;

        return $this;
    }

    public function highlightWhen(string $operator, mixed $value, string $tone, ?string $tooltip = null): static
    {
        $allowed = ['<', '<=', '=', '==', '!=', '>=', '>', 'between'];

        if (! in_array($operator, $allowed, true)) {
            throw new InvalidArgumentException("Unsupported highlightWhen operator [{$operator}].");
        }

        $this->highlightRules[] = [
            'kind' => 'value',
            'operator' => $operator,
            'value' => $value,
            'tone' => $tone,
            'tooltip' => $tooltip,
        ];

        return $this;
    }

    /**
     * @param  list<string>  $columns
     */
    public function select(array $columns): static
    {
        $this->selectColumns = array_values($columns);

        return $this;
    }

    /**
     * @param  list<string>|string  $relations
     */
    public function with(array|string $relations): static
    {
        $this->eagerLoads = array_values(is_array($relations) ? $relations : [$relations]);

        return $this;
    }

    /**
     * @param  array<class-string<Model>, list<string>|string>  $morphMap
     */
    public function withMorph(string $relation, array $morphMap): static
    {
        $existing = $this->morphEagerLoads[$relation] ?? [];

        foreach ($morphMap as $morphClass => $relations) {
            $normalized = is_array($relations) ? $relations : [$relations];

            if (isset($existing[$morphClass])) {
                $previous = is_array($existing[$morphClass]) ? $existing[$morphClass] : [$existing[$morphClass]];
                $existing[$morphClass] = array_merge($previous, $normalized);
            } else {
                $existing[$morphClass] = $normalized;
            }
        }

        $this->morphEagerLoads[$relation] = $existing;

        return $this;
    }

    public function sortable(bool|Closure $sortable = true): static
    {
        $this->sortable = $sortable;

        return $this;
    }

    public function nulls(?NullsPosition $position): static
    {
        $this->nulls = $position;

        return $this;
    }

    public function coalesce(mixed $value): static
    {
        $this->coalesce = $value;
        $this->hasCoalesce = true;

        return $this;
    }

    public function defaultSort(string $direction = 'asc', int $priority = 0): static
    {
        $normalized = strtolower($direction);
        $this->isDefaultSort = true;
        $this->defaultSortDirection = $normalized === 'desc' ? 'desc' : 'asc';
        $this->defaultSortPriority = $priority;

        return $this;
    }

    public function searchable(bool|Closure $searchable = true): static
    {
        $this->searchable = $searchable;

        return $this;
    }

    public function description(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function unit(?string $unit): static
    {
        $this->unit = $unit;

        return $this;
    }

    /**
     * AI-only unit label + optional grounding note. Never affects rendering/export.
     * Passing null falls back to unit().
     */
    public function aiUnit(?string $unit = null, ?string $note = null): static
    {
        $this->aiUnit = $this->sanitizeAiText($unit, 40);

        if (func_num_args() >= 2) {
            $this->aiUnitNote = $this->sanitizeAiText($note, 160);
        }

        return $this;
    }

    /**
     * Declares that stored values are minor units at $minorUnitScale (1 = major units,
     * 100 = cents, 1000 = mills) and optionally the ISO-4217 currency code.
     *
     * @throws InvalidArgumentException when $minorUnitScale is outside 1..1_000_000.
     */
    public function aiScale(?int $minorUnitScale = null, ?string $currencyCode = null, ?string $note = null): static
    {
        if ($minorUnitScale !== null && ($minorUnitScale < 1 || $minorUnitScale > 1_000_000)) {
            throw new InvalidArgumentException("Invalid aiScale [{$minorUnitScale}] for column [{$this->key}]. Expected 1..1000000.");
        }

        $this->aiMinorUnitScale = $minorUnitScale;

        if (func_num_args() >= 2) {
            $cleanCurrency = $this->sanitizeAiText($currencyCode, 16);
            $upper = $cleanCurrency !== null ? strtoupper($cleanCurrency) : null;
            $this->aiCurrencyCode = $upper !== null && preg_match('/^[A-Z]{3}$/', $upper) === 1 ? $upper : null;
        }

        if (func_num_args() >= 3) {
            $this->aiUnitNote = $this->sanitizeAiText($note, 160);
        }

        return $this;
    }

    /**
     * Explicit, per-column opt-in for database-derived distinct value hints.
     */
    public function allowAiValueHints(bool $enabled = true): static
    {
        $this->allowAiValueHints = $enabled;

        return $this;
    }

    public function dynamic(bool $dynamic = true): static
    {
        $this->dynamic = $dynamic;

        return $this;
    }

    public function align(Alignment $alignment): static
    {
        $this->align = $alignment;

        return $this;
    }

    public function alignLeft(): static
    {
        return $this->align(Alignment::Left);
    }

    public function alignCenter(): static
    {
        return $this->align(Alignment::Center);
    }

    public function alignRight(): static
    {
        return $this->align(Alignment::Right);
    }

    public function toggleable(bool $toggleable = true): static
    {
        $this->toggleable = $toggleable;

        return $this;
    }

    public function hiddenByDefault(bool $hidden = true): static
    {
        $this->hiddenByDefault = $hidden;

        return $this;
    }

    public function pinnable(bool $pinnable = true): static
    {
        $this->pinnable = $pinnable;

        return $this;
    }

    public function defaultPin(?PinPosition $pin): static
    {
        $this->defaultPin = $pin;

        return $this;
    }

    public function resizable(bool $resizable = true): static
    {
        $this->resizable = $resizable;

        return $this;
    }

    public function wrap(WrapMode $wrap): static
    {
        $this->wrap = $wrap;

        return $this;
    }

    public function width(?string $width, ?string $minWidth = null, ?string $maxWidth = null): static
    {
        $this->width = $width;
        $this->minWidth = $minWidth;
        $this->maxWidth = $maxWidth;

        return $this;
    }

    public function visible(bool|Closure $condition): static
    {
        $this->visible = $condition;

        return $this;
    }

    public function exportable(bool $exportable = true): static
    {
        $this->exportable = $exportable;

        return $this;
    }

    public function exportFormat(Closure $formatter): static
    {
        $this->exportFormatter = $formatter;

        return $this;
    }

    public function exportSeparator(string $separator = ', '): static
    {
        $this->exportSeparator = $separator;

        return $this;
    }

    public function getExportSeparator(): string
    {
        return $this->exportSeparator;
    }

    public function exportMultiSelect(
        XlsxMultiSelectMode $mode,
        int $minSlots = 3,
        ?int $maxSlots = null,
        bool $autoExpand = true,
        string $slotHeaderPattern = '{label} [{n}]',
        ?string $sheetName = null,
    ): static {
        $this->exportMultiSelectMode = $mode;

        if ($mode === XlsxMultiSelectMode::Slots) {
            $this->exportSlotConfig = new XlsxSlotConfig(
                minSlots: $minSlots,
                maxSlots: $maxSlots,
                autoExpand: $autoExpand,
                headerPattern: $slotHeaderPattern,
            );
        } elseif ($mode === XlsxMultiSelectMode::Matrix) {
            $this->exportMatrixConfig = new XlsxMatrixConfig(
                columnKey: $this->key,
                sheetName: $sheetName ?? ('Matrix_'.Str::studly($this->key)),
            );
        }

        return $this;
    }

    public function exportSlots(
        int $minSlots = 3,
        ?int $maxSlots = null,
        bool $autoExpand = true,
        string $headerPattern = '{label} [{n}]',
        bool $allowDuplicates = false,
        string $overflow = 'join_last',
    ): static {
        $this->exportMultiSelectMode = XlsxMultiSelectMode::Slots;
        $this->exportSlotConfig = new XlsxSlotConfig(
            minSlots: $minSlots,
            maxSlots: $maxSlots,
            autoExpand: $autoExpand,
            headerPattern: $headerPattern,
            allowDuplicates: $allowDuplicates,
            overflow: $overflow,
        );

        return $this;
    }

    public function exportMatrix(
        ?string $sheetName = null,
        string $checkedValue = 'Yes',
        string $uncheckedValue = '',
        int $maxOptions = 100,
        ?string $parentKeyColumn = null,
        int $maxValidationRows = 1000,
    ): static {
        $this->exportMultiSelectMode = XlsxMultiSelectMode::Matrix;
        $this->exportMatrixConfig = new XlsxMatrixConfig(
            columnKey: $this->key,
            sheetName: $sheetName ?? ('Matrix_'.Str::studly($this->key)),
            parentKeyColumn: $parentKeyColumn,
            checkedValue: $checkedValue,
            uncheckedValue: $uncheckedValue,
            maxOptions: $maxOptions,
            maxValidationRows: $maxValidationRows,
        );

        return $this;
    }

    public function exportChildSheet(
        string|XlsxChildSheet $sheetOrRelation,
        ?string $valueAttribute = null,
        ?string $sheetName = null,
    ): static {
        $this->exportMultiSelectMode = XlsxMultiSelectMode::ChildSheet;
        $this->exportChildSheet = $sheetOrRelation instanceof XlsxChildSheet
            ? $sheetOrRelation
            : XlsxChildSheet::fromValues(
                key: $this->key,
                relation: $sheetOrRelation,
                attribute: $valueAttribute ?? 'name',
                sheetName: $sheetName,
            );

        return $this;
    }

    public function getExportMultiSelectMode(): ?XlsxMultiSelectMode
    {
        return $this->exportMultiSelectMode;
    }

    public function getExportSlotConfig(): ?XlsxSlotConfig
    {
        return $this->exportSlotConfig;
    }

    public function getExportMatrixConfig(): ?XlsxMatrixConfig
    {
        return $this->exportMatrixConfig;
    }

    public function getExportChildSheet(): ?XlsxChildSheet
    {
        return $this->exportChildSheet;
    }

    public function exportHierarchy(
        string $relationPath,
        string $parentAttr,
        string $childAttr,
        string $pathDelimiter = ' > ',
    ): static {
        $trimmedPath = trim($relationPath);
        $segments = $trimmedPath === '' ? [] : explode('.', $trimmedPath);

        if (count($segments) !== 2 || trim($segments[0]) === '' || trim($segments[1]) === '') {
            throw new InvalidArgumentException('exportHierarchy() requires a 2-level dot relation path such as "categories.subcategories".');
        }

        $normalizedPath = trim($segments[0]).'.'.trim($segments[1]);
        $trimmedParentAttr = trim($parentAttr);
        $trimmedChildAttr = trim($childAttr);

        if ($trimmedParentAttr === '' || $trimmedChildAttr === '') {
            throw new InvalidArgumentException('exportHierarchy() requires non-empty parentAttr and childAttr.');
        }

        if ($pathDelimiter === '') {
            throw new InvalidArgumentException('exportHierarchy() requires a non-empty pathDelimiter.');
        }

        $this->exportHierarchyConfig = [
            'relation_path' => $normalizedPath,
            'parent_attr' => $trimmedParentAttr,
            'child_attr' => $trimmedChildAttr,
            'path_delimiter' => $pathDelimiter,
        ];

        $alreadyRegistered = false;

        foreach ($this->eagerLoads as $declared) {
            if (explode(':', $declared, 2)[0] === $normalizedPath) {
                $alreadyRegistered = true;

                break;
            }
        }

        if (! $alreadyRegistered) {
            $this->eagerLoads[] = $normalizedPath;
        }

        return $this;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function meta(array $meta): static
    {
        $this->meta = $meta;

        return $this;
    }

    /**
     * @param  Summarizer|list<Summarizer>  $summarizers
     */
    public function summarize(Summarizer|array $summarizers): static
    {
        $items = is_array($summarizers) ? $summarizers : [$summarizers];

        foreach ($items as $item) {
            if ($item instanceof Summarizer) {
                $this->summarizers[] = $item;
            }
        }

        return $this;
    }

    /**
     * @return list<Summarizer>
     */
    public function getSummarizers(): array
    {
        return $this->summarizers;
    }

    public function hasSummarizers(): bool
    {
        return $this->summarizers !== [];
    }

    public function unindexedOk(bool $ok = true): static
    {
        $this->unindexedOk = $ok;

        return $this;
    }

    public function isUnindexedOk(): bool
    {
        return $this->unindexedOk;
    }

    public function mobilePrimary(bool $primary = true): static
    {
        $this->mobilePrimary = $primary;

        return $this;
    }

    public function isMobilePrimary(): bool
    {
        return $this->mobilePrimary;
    }

    public function mobileBadge(bool $badge = true): static
    {
        $this->mobileBadge = $badge;

        return $this;
    }

    public function isMobileBadge(): bool
    {
        return $this->mobileBadge;
    }

    public function mobileHidden(bool $hidden = true): static
    {
        $this->mobileHidden = $hidden;

        return $this;
    }

    public function isMobileHidden(): bool
    {
        return $this->mobileHidden;
    }

    public function priority(?int $priority): static
    {
        $this->priority = $priority;

        return $this;
    }

    public function getPriority(): ?int
    {
        return $this->priority;
    }

    public function allowConditionalFormatting(bool $allowed = true): static
    {
        if ($allowed && $this->component instanceof MaskedTextCell) {
            throw new InvalidArgumentException("MaskedTextCell column [{$this->key}] cannot be opted into conditional formatting.");
        }

        if ($allowed && $this->component instanceof AttachmentCell) {
            throw new InvalidArgumentException("AttachmentCell column [{$this->key}] cannot be opted into conditional formatting.");
        }

        $this->conditionallyFormattable = $allowed;

        return $this;
    }

    public function isConditionallyFormattable(): bool
    {
        if ($this->component instanceof MaskedTextCell || $this->component instanceof AttachmentCell) {
            return false;
        }

        if ($this->conditionallyFormattable !== null) {
            return $this->conditionallyFormattable;
        }

        if (
            $this->component instanceof ActionButtonCell
            || $this->component instanceof AvatarCell
            || $this->component instanceof TagListCell
            || ($this->component instanceof SelectCell && $this->component->isMultiple())
        ) {
            return false;
        }

        return true;
    }

    public function comparable(
        bool|ColumnComparisonRule $enabled = true,
        ComparisonPolarity|string|null $polarity = null,
        ComparisonFormat|string|null $format = null,
        ZeroBaselineBehavior|string|null $zeroBaseline = null,
        ?bool $sparkline = null,
        ?string $aggregate = null,
    ): static {
        $wantsEnabled = $enabled instanceof ColumnComparisonRule
            ? $enabled->isEnabled()
            : $enabled;

        if ($wantsEnabled && $this->component instanceof MaskedTextCell) {
            throw new InvalidArgumentException("MaskedTextCell column [{$this->key}] cannot be opted into period comparisons.");
        }

        if ($enabled === false) {
            $this->comparisonRule = null;
            $this->comparisonExcluded = true;

            return $this;
        }

        if ($enabled instanceof ColumnComparisonRule) {
            $this->comparisonRule = $enabled;
            $this->comparisonExcluded = ! $enabled->isEnabled();

            return $this;
        }

        $this->comparisonRule = ColumnComparisonRule::make(
            enabled: true,
            polarity: $polarity,
            format: $format,
            zeroBaseline: $zeroBaseline,
            sparkline: $sparkline,
            aggregate: $aggregate,
        );
        $this->comparisonExcluded = false;

        return $this;
    }

    public function getComparisonRule(): ?ColumnComparisonRule
    {
        return $this->comparisonRule;
    }

    public function isComparisonExcluded(): bool
    {
        return $this->comparisonExcluded;
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getAttribute(): string
    {
        return $this->attribute;
    }

    public function getJsonPath(): ?string
    {
        return $this->jsonPath;
    }

    public function hasJsonPath(): bool
    {
        return $this->jsonPath !== null;
    }

    /**
     * @return CellComponent<TRow>
     */
    public function getComponent(): CellComponent
    {
        return $this->component;
    }

    public function getValueResolver(): ?Closure
    {
        return $this->valueResolver;
    }

    /**
     * @return list<string>
     */
    public function getSelectColumns(): array
    {
        return $this->selectColumns;
    }

    /**
     * @return list<string>
     */
    public function getEagerLoads(): array
    {
        $loads = $this->eagerLoads;

        if ($this->exportHierarchyConfig !== null) {
            $hierarchyPath = $this->exportHierarchyConfig['relation_path'];
            $covered = false;

            foreach ($loads as $declared) {
                if (explode(':', $declared, 2)[0] === $hierarchyPath) {
                    $covered = true;

                    break;
                }
            }

            if (! $covered) {
                $loads[] = $hierarchyPath;
            }
        }

        if ($this->jsonPath !== null) {
            return $loads;
        }

        $wildcardLoad = ExportValueExtractor::extractWildcardEagerLoad($this->attribute);

        if ($wildcardLoad === null) {
            return $loads;
        }

        foreach ($loads as $declared) {
            if (explode(':', $declared, 2)[0] === $wildcardLoad) {
                return $loads;
            }
        }

        return [...$loads, $wildcardLoad];
    }

    /**
     * @return array<string, array<class-string<Model>, list<string>|string>>
     */
    public function getMorphEagerLoads(): array
    {
        return $this->morphEagerLoads;
    }

    public function isSortable(): bool
    {
        return $this->sortable !== false;
    }

    public function getSortCallback(): ?Closure
    {
        return $this->sortable instanceof Closure ? $this->sortable : null;
    }

    public function getNullsPosition(): ?NullsPosition
    {
        return $this->nulls;
    }

    public function hasCoalesce(): bool
    {
        return $this->hasCoalesce;
    }

    public function getCoalesceValue(): mixed
    {
        return $this->coalesce;
    }

    public function hasDefaultSort(): bool
    {
        return $this->isDefaultSort;
    }

    public function getDefaultSortDirection(): string
    {
        return $this->defaultSortDirection;
    }

    public function getDefaultSortPriority(): int
    {
        return $this->defaultSortPriority;
    }

    public function isSearchable(): bool
    {
        return $this->searchable !== false;
    }

    public function getSearchCallback(): ?Closure
    {
        return $this->searchable instanceof Closure ? $this->searchable : null;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getUnit(): ?string
    {
        return $this->unit;
    }

    public function getAiUnit(): ?string
    {
        return $this->aiUnit;
    }

    public function getAiScaleNote(): ?string
    {
        return $this->aiUnitNote;
    }

    public function getAiMinorUnitScale(): ?int
    {
        return $this->aiMinorUnitScale;
    }

    public function getAiCurrencyCode(): ?string
    {
        return $this->aiCurrencyCode;
    }

    public function allowsAiValueHints(): bool
    {
        return $this->allowAiValueHints && ! ($this->component instanceof MaskedTextCell);
    }

    private function sanitizeAiText(?string $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        $clean = Bcp47Locale::stripUnsafeBidiAndControl($value);
        $clean = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $clean);
        $clean = trim($clean);

        return $clean !== '' ? mb_substr($clean, 0, $maxLength) : null;
    }

    public function isDynamic(): bool
    {
        return $this->dynamic;
    }

    public function getAlign(): Alignment
    {
        return $this->align;
    }

    public function isToggleable(): bool
    {
        return $this->toggleable;
    }

    public function isHiddenByDefault(): bool
    {
        return $this->hiddenByDefault;
    }

    public function isPinnable(): bool
    {
        return $this->pinnable;
    }

    public function getDefaultPin(): ?PinPosition
    {
        return $this->defaultPin;
    }

    public function isResizable(): bool
    {
        return $this->resizable;
    }

    public function getWrap(): WrapMode
    {
        return $this->wrap;
    }

    public function getWidth(): ?string
    {
        return $this->width;
    }

    public function getMinWidth(): ?string
    {
        return $this->minWidth;
    }

    public function getMaxWidth(): ?string
    {
        return $this->maxWidth;
    }

    public function isVisible(Request $request): bool
    {
        if ($this->visible instanceof Closure) {
            return (bool) ($this->visible)($request);
        }

        return $this->visible;
    }

    public function isExportable(): bool
    {
        return $this->exportable;
    }

    public function hasExportFormatter(): bool
    {
        return $this->exportFormatter !== null;
    }

    public function sensitive(bool|string $sensitive = true): static
    {
        if (is_string($sensitive)) {
            $trimmed = trim($sensitive);
            $this->sensitive = $trimmed !== '';
            $this->sensitivityCategory = $trimmed !== '' ? $trimmed : null;
        } else {
            $this->sensitive = $sensitive;

            if (! $sensitive) {
                $this->sensitivityCategory = null;
            }
        }

        return $this;
    }

    public function exportRedaction(RedactionStrategy|Closure $strategy): static
    {
        $this->exportRedaction = $strategy;

        return $this;
    }

    public function isSensitive(): bool
    {
        return $this->sensitive || $this->component instanceof MaskedTextCell;
    }

    public function getSensitivityCategory(): ?string
    {
        return $this->sensitivityCategory;
    }

    public function getExportRedaction(): RedactionStrategy|Closure|null
    {
        return $this->exportRedaction;
    }

    /**
     * Format the column value for export (respecting MaskedTextCell unmasked opt-in and AttachmentCell view authorization).
     *
     * @param  TRow  $row
     * @param  AbstractTable<mixed>|null  $table
     */
    public function formatForExport(
        mixed $row,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): mixed {
        $raw = $this->extractValue($row);

        if ($this->component instanceof MaskedTextCell && ! $this->component->allowsExportUnmasked($request)) {
            return $this->component->serializeValue($raw, $row);
        }

        if ($this->component instanceof AttachmentCell) {
            if (! $this->component->canViewForExport($request, $row, $table, $config)) {
                return '';
            }

            if ($this->exportFormatter !== null) {
                return $this->invokeAttachmentExportFormatter($this->component, $raw, $row, $request, $table, $config, '');
            }

            return $this->normalizeExportValue($this->component->formatColumnForExport($this, $row, $request, $table, $config));
        }

        if ($this->exportFormatter !== null) {
            return ($this->exportFormatter)($raw, $row, $request);
        }

        if ($this->exportHierarchyConfig !== null) {
            return ExportValueExtractor::extractHierarchy(
                row: $row,
                relationPath: $this->exportHierarchyConfig['relation_path'],
                parentAttr: $this->exportHierarchyConfig['parent_attr'],
                childAttr: $this->exportHierarchyConfig['child_attr'],
                pathDelimiter: $this->exportHierarchyConfig['path_delimiter'],
                separator: $this->exportSeparator,
            );
        }

        if ($this->component instanceof MaskedTextCell) {
            return $this->normalizeExportValue($raw);
        }

        if ($this->component instanceof CustomCell) {
            return $this->normalizeExportValue($this->component->serializeValue($raw, $row));
        }

        if ($this->component instanceof SelectCell && $this->component->isMultiple()) {
            return $this->normalizeExportValue($this->component->serializeValue($raw, $row));
        }

        if ($this->component instanceof TagListCell) {
            $isNested = false;

            if (is_array($raw) || $raw instanceof Traversable) {
                foreach ($raw as $item) {
                    if (is_array($item) || $item instanceof Traversable) {
                        $isNested = true;

                        break;
                    }
                }
            }

            if ($isNested) {
                return $this->normalizeExportValue($raw);
            }

            return $this->normalizeExportValue($this->component->serializeValue($raw, $row));
        }

        if ($this->component instanceof SelectCell && $this->component->isMultiple()) {
            return $this->normalizeExportValue($this->component->serializeValue($raw, $row));
        }

        if (
            $raw instanceof Traversable
            || $raw instanceof Model
            || is_array($raw)
            || ($this->component instanceof TextCell && $raw instanceof DateTimeInterface)
        ) {
            return $this->normalizeExportValue($raw);
        }

        return $this->normalizeExportValue($this->component->serializeValue($raw, $row));
    }

    private function normalizeExportValue(mixed $value): mixed
    {
        return ExportValueExtractor::normalize($value, $this->exportSeparator);
    }

    /**
     * Extract individual normalized values as a list<string> prior to delimiter joining.
     *
     * @param  TRow  $row
     * @param  AbstractTable<mixed>|null  $table
     * @return list<string>
     */
    public function extractExportValues(
        mixed $row,
        Request $request,
        ?AbstractTable $table = null,
        ?TableConfig $config = null,
    ): array {
        $raw = $this->extractValue($row);

        if ($this->component instanceof MaskedTextCell && ! $this->component->allowsExportUnmasked($request)) {
            $masked = $this->component->serializeValue($raw, $row);

            return is_scalar($masked) && (string) $masked !== '' ? [(string) $masked] : [];
        }

        if ($this->component instanceof AttachmentCell) {
            if (! $this->component->canViewForExport($request, $row, $table, $config)) {
                return [];
            }

            if ($this->exportFormatter !== null) {
                return $this->coerceExportValueList(
                    $this->invokeAttachmentExportFormatter($this->component, $raw, $row, $request, $table, $config, []),
                );
            }

            return $this->component->extractExportFilenames($this, $row, $request, $table, $config);
        }

        if ($this->exportFormatter !== null) {
            return $this->coerceExportValueList(($this->exportFormatter)($raw, $row, $request));
        }

        if ($this->exportHierarchyConfig !== null) {
            $hierarchy = ExportValueExtractor::extractHierarchy(
                row: $row,
                relationPath: $this->exportHierarchyConfig['relation_path'],
                parentAttr: $this->exportHierarchyConfig['parent_attr'],
                childAttr: $this->exportHierarchyConfig['child_attr'],
                pathDelimiter: $this->exportHierarchyConfig['path_delimiter'],
                separator: $this->exportSeparator,
            );

            return $this->splitExportString($hierarchy);
        }

        if ($this->component instanceof SelectCell && $this->component->isMultiple()) {
            return $this->coerceExportValueList($this->component->serializeValue($raw, $row));
        }

        if ($this->component instanceof TagListCell) {
            if (is_array($raw) || $raw instanceof Traversable) {
                $isNested = false;

                foreach ($raw as $item) {
                    if (is_array($item) || $item instanceof Traversable) {
                        $isNested = true;

                        break;
                    }
                }

                if ($isNested) {
                    return $this->coerceExportValueList($raw);
                }
            }

            $tags = $this->component->serializeValue($raw, $row);
            $preferValue = $this->component->getValueAttribute() !== null || $this->component->getLabels() !== [];
            $values = [];

            foreach ($tags as $tag) {
                $candidate = $preferValue ? ($tag['value'] ?? '') : ($tag['label'] ?? '');

                if ($candidate !== '') {
                    $values[] = $candidate;
                }
            }

            return $values;
        }

        if ($this->component instanceof CustomCell) {
            return $this->coerceExportValueList($this->component->serializeValue($raw, $row));
        }

        if ($raw instanceof Traversable || is_array($raw)) {
            return $this->coerceExportValueList($raw);
        }

        if (is_string($raw)) {
            return $this->splitExportString($raw);
        }

        $normalized = $this->normalizeExportValue($this->component->serializeValue($raw, $row));

        if ($normalized === null || $normalized === '') {
            return [];
        }

        if (is_bool($normalized)) {
            return [$normalized ? 'true' : 'false'];
        }

        return is_scalar($normalized) ? [(string) $normalized] : [json_encode($normalized, JSON_THROW_ON_ERROR)];
    }

    /**
     * @param  AttachmentCell<mixed>  $cell
     * @param  TRow  $row
     * @param  AbstractTable<mixed>|null  $table
     */
    private function invokeAttachmentExportFormatter(
        AttachmentCell $cell,
        mixed $raw,
        mixed $row,
        Request $request,
        ?AbstractTable $table,
        ?TableConfig $config,
        mixed $emptyResult,
    ): mixed {
        /** @var Closure $formatter */
        $formatter = $this->exportFormatter;

        if ($cell->hasExplicitAuthorization('view')) {
            $authorized = $cell->extractAuthorizedExportRecords($this, $row, $request, $table, $config);

            if ($authorized === null) {
                return $emptyResult;
            }

            return $formatter($authorized, $row, $request);
        }

        return $formatter($raw, $row, $request);
    }

    /**
     * @return list<string>
     */
    private function coerceExportValueList(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        if ($value instanceof Traversable) {
            $value = iterator_to_array($value, false);
        }

        if (is_string($value)) {
            return $this->splitExportString($value);
        }

        if (! is_array($value)) {
            $normalized = ExportValueExtractor::normalize($value, $this->exportSeparator);

            if ($normalized === null || $normalized === '') {
                return [];
            }

            if (is_bool($normalized)) {
                return [$normalized ? 'true' : 'false'];
            }

            return is_scalar($normalized) ? [(string) $normalized] : [];
        }

        $items = [];

        foreach ($value as $entry) {
            if ($entry instanceof Traversable) {
                $entry = iterator_to_array($entry, false);
            }

            if (is_array($entry) && array_is_list($entry)) {
                foreach ($this->coerceExportValueList($entry) as $nested) {
                    $items[] = $nested;
                }

                continue;
            }

            $normalized = ExportValueExtractor::normalize($entry, $this->exportSeparator);

            if ($normalized === null || $normalized === '') {
                continue;
            }

            if (is_bool($normalized)) {
                $items[] = $normalized ? 'true' : 'false';
            } elseif (is_scalar($normalized)) {
                $items[] = (string) $normalized;
            }
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private function splitExportString(string $raw): array
    {
        $trimmedRaw = trim($raw);

        if ($trimmedRaw === '') {
            return [];
        }

        $sep = trim($this->exportSeparator) !== '' ? trim($this->exportSeparator) : $this->exportSeparator;

        if ($sep === '' || ! str_contains($trimmedRaw, $sep)) {
            return [$trimmedRaw];
        }

        $parts = [];

        foreach (explode($sep, $trimmedRaw) as $part) {
            $trimmed = trim($part);

            if ($trimmed !== '') {
                $parts[] = $trimmed;
            }
        }

        return $parts;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    public function isSubqueryAlias(): bool
    {
        return false;
    }

    public function isRelationAggregate(): bool
    {
        return false;
    }

    /**
     * @param  Builder<Model>  $query
     */
    public function applyAggregate(Builder $query): void {}

    public function usesDotRelation(): bool
    {
        return $this->jsonPath === null && str_contains($this->attribute, '.');
    }

    public function assertValidEditableConfiguration(): void
    {
        if (! $this->component->usesDefaultSave()) {
            return;
        }

        if ($this instanceof ComputedColumn || $this->isRelationAggregate()) {
            throw InvalidEditableColumnException::forColumn($this->key, $this::class, 'aggregate_or_computed');
        }

        if ($this->valueResolver !== null && ! ($this->component->allowsRelationSave() && $this->component->hasExplicitSaveRelation())) {
            throw InvalidEditableColumnException::forColumn($this->key, $this::class, 'value_closure');
        }

        if ($this->jsonPath === null && $this->usesDotRelation() && ! $this->component->allowsRelationSave()) {
            throw InvalidEditableColumnException::forColumn($this->key, $this::class, 'dot_relation');
        }
    }

    public static function isSafeRelationMethod(Model $model, string $segment): bool
    {
        if ($segment === '' || $model->hasAttributeMutator($segment)) {
            return false;
        }

        if ($model->relationLoaded($segment)) {
            return true;
        }

        if ($model->relationResolver($model::class, $segment) !== null) {
            return true;
        }

        return self::$safeRelationReflectionCache[$model::class.'::'.$segment]
            ??= self::isSafeRelationMethodByReflection($model, $segment);
    }

    private static function isSafeRelationMethodByReflection(Model $model, string $segment): bool
    {
        if (! method_exists($model, $segment) || method_exists(Model::class, $segment)) {
            return false;
        }

        if (isset(self::softDeleteMethodSet()[$segment])) {
            return false;
        }

        $ref = new ReflectionMethod($model, $segment);

        if (! $ref->isPublic() || $ref->isStatic() || $ref->getNumberOfRequiredParameters() > 0) {
            return false;
        }

        $declaringClass = $ref->getDeclaringClass()->getName();

        if ($declaringClass === Model::class || str_starts_with($declaringClass, 'Illuminate\\Database\\Eloquent\\Concerns\\')) {
            return false;
        }

        $returnType = $ref->getReturnType();

        if ($returnType instanceof ReflectionNamedType) {
            return ! $returnType->isBuiltin() && is_a($returnType->getName(), Relation::class, true);
        }

        if ($returnType instanceof ReflectionUnionType) {
            foreach ($returnType->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && ! $member->isBuiltin() && is_a($member->getName(), Relation::class, true)) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * @return array<string, int>
     */
    private static function softDeleteMethodSet(): array
    {
        return self::$softDeleteMethods ??= array_flip(get_class_methods(SoftDeletes::class) ?: []);
    }

    public static function isValidRelationPath(Model $root, string $relationPath): bool
    {
        if ($relationPath === '') {
            return false;
        }

        $segments = explode('.', $relationPath);
        $lastIndex = count($segments) - 1;
        $current = $root;

        foreach ($segments as $index => $segment) {
            if (! $current instanceof Model || ! self::isSafeRelationMethod($current, $segment)) {
                return false;
            }

            if ($current->relationLoaded($segment)) {
                $loaded = $current->getRelation($segment);

                if ($loaded instanceof Model) {
                    $current = $loaded;

                    continue;
                }
            }

            try {
                $relation = Relation::noConstraints(static fn (): mixed => $current->{$segment}());
            } catch (\Throwable) {
                return false;
            }

            if (! $relation instanceof Relation) {
                return false;
            }

            if ($relation instanceof MorphTo) {
                $morphType = $current->getAttribute($relation->getMorphType());

                if (is_string($morphType) && $morphType !== '') {
                    $resolvedClass = Relation::getMorphedModel($morphType) ?? $morphType;

                    if (
                        class_exists($resolvedClass)
                        && is_subclass_of($resolvedClass, Model::class)
                        && ! (new ReflectionClass($resolvedClass))->isAbstract()
                    ) {
                        $current = new $resolvedClass;

                        continue;
                    }

                    return false;
                }

                if ($index === $lastIndex) {
                    return true;
                }

                $softDeleteMethods = self::softDeleteMethodSet();

                for ($remainingIndex = $index + 1; $remainingIndex <= $lastIndex; $remainingIndex++) {
                    $remainingSegment = $segments[$remainingIndex];

                    if (
                        preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $remainingSegment) !== 1
                        || method_exists(Model::class, $remainingSegment)
                        || isset($softDeleteMethods[$remainingSegment])
                    ) {
                        return false;
                    }
                }

                return true;
            }

            $current = $relation->getRelated();
        }

        return true;
    }

    public static function resolveRelatedModel(mixed $row, string $relationPath, bool $throwOnInvalid = false): ?Model
    {
        $notEditable = static function () use ($throwOnInvalid): null {
            if ($throwOnInvalid) {
                throw ValidationException::withMessages([
                    'value' => [FriendlyValidationMessages::line('relation_not_editable', 'This field cannot be edited directly here.')],
                ]);
            }

            return null;
        };

        if (! $row instanceof Model || $relationPath === '') {
            return $notEditable();
        }

        $current = $row;

        foreach (explode('.', $relationPath) as $segment) {
            if (! $current instanceof Model || ! self::isSafeRelationMethod($current, $segment)) {
                return $notEditable();
            }

            try {
                $next = $current->getRelationValue($segment);
            } catch (LogicException) {
                return $notEditable();
            }

            if ($next instanceof Collection) {
                if ($throwOnInvalid) {
                    throw ValidationException::withMessages([
                        'value' => [FriendlyValidationMessages::line('relation_collection_not_editable', 'Multiple linked items cannot be edited inline in a single cell.')],
                    ]);
                }

                return null;
            }

            if (! $next instanceof Model || ! $next->exists) {
                if ($throwOnInvalid) {
                    throw ValidationException::withMessages([
                        'value' => [FriendlyValidationMessages::line('related_record_missing', 'There is no linked record to update yet.')],
                    ]);
                }

                return null;
            }

            $current = $next;
        }

        return $current;
    }

    /**
     * @param  TRow  $row
     */
    public function extractValue(mixed $row): mixed
    {
        if ($this->valueResolver !== null) {
            return ($this->valueResolver)($row);
        }

        if ($this->jsonPath !== null) {
            return data_get($row, $this->dotJsonPath ?? str_replace('->', '.', $this->jsonPath));
        }

        return ExportValueExtractor::extract($row, $this->attribute);
    }

    /**
     * Resolve sparse per-cell highlight metadata (tone and/or tooltip).
     *
     * @param  TRow  $row
     * @return array{tone?: string, tooltip?: string}
     */
    public function resolveCellMeta(
        mixed $row,
        mixed $rawValue,
        string $timezone = 'UTC',
        CarbonImmutable|string|null $nowIso = null,
    ): array {
        $tone = null;
        $tooltip = null;

        if ($this->highlightRules !== []) {
            if ($nowIso instanceof CarbonImmutable) {
                $now = $nowIso->timezoneName === $timezone
                    ? $nowIso
                    : $nowIso->setTimezone($timezone);
            } elseif ($nowIso !== null && $nowIso !== '') {
                $now = CarbonImmutable::parse($nowIso)->setTimezone($timezone);
            } else {
                $now = CarbonImmutable::now($timezone);
            }

            foreach ($this->highlightRules as $rule) {
                if ($this->matchesHighlightRule($rule, $rawValue, $timezone, $now)) {
                    $tone = $rule['tone'];
                    $tooltip = $rule['tooltip'];

                    break;
                }
            }
        }

        if ($this->cellToneResolver !== null) {
            $resolvedTone = ($this->cellToneResolver)($row);

            if (is_string($resolvedTone) && $resolvedTone !== '') {
                $tone = $resolvedTone;
            }
        }

        if ($this->cellTooltipResolver !== null) {
            $resolvedTooltip = ($this->cellTooltipResolver)($row);

            if (is_string($resolvedTooltip) && $resolvedTooltip !== '') {
                $tooltip = $resolvedTooltip;
            }
        }

        $meta = [];

        if (is_string($tone) && $tone !== '') {
            $meta['tone'] = $tone;
        }

        if (is_string($tooltip) && $tooltip !== '') {
            $meta['tooltip'] = $tooltip;
        }

        return $meta;
    }

    /**
     * @param  array{kind: string, operator: string, value: mixed, tone: string, tooltip: string|null, days?: int}  $rule
     */
    private function matchesHighlightRule(array $rule, mixed $rawValue, string $timezone, CarbonImmutable $now): bool
    {
        if ($rule['kind'] !== 'value') {
            $date = $this->parseDateForHighlight($rawValue, $timezone);

            if ($date === null) {
                return false;
            }

            return match ($rule['kind']) {
                'date_past' => $date->lt($now),
                'date_future' => $date->gt($now),
                'date_today' => $date->isSameDay($now),
                'date_within_days' => $this->matchesWithinDays($date, $now, (int) ($rule['days'] ?? 0)),
                default => false,
            };
        }

        $normalized = ScalarNormalizer::enumValue($rawValue);

        $target = $rule['value'];
        $op = $rule['operator'];

        if ($op === '=' || $op === '==') {
            return is_numeric($normalized) && is_numeric($target)
                ? (float) $normalized === (float) $target
                : $normalized === $target;
        }

        if ($op === '!=') {
            return is_numeric($normalized) && is_numeric($target)
                ? (float) $normalized !== (float) $target
                : $normalized !== $target;
        }

        if ($normalized === null || $normalized === '') {
            return false;
        }

        if ($op === 'between') {
            if (! is_array($target) || count($target) < 2) {
                return false;
            }

            $min = $target[0] ?? null;
            $max = $target[1] ?? null;

            if (! is_numeric($normalized) || ! is_numeric($min) || ! is_numeric($max)) {
                return false;
            }

            $num = (float) $normalized;

            return $num >= (float) $min && $num <= (float) $max;
        }

        if (! is_numeric($normalized) || ! is_numeric($target)) {
            return false;
        }

        $left = (float) $normalized;
        $right = (float) $target;

        return match ($op) {
            '<' => $left < $right,
            '<=' => $left <= $right,
            '>' => $left > $right,
            '>=' => $left >= $right,
            default => false,
        };
    }

    private function matchesWithinDays(CarbonImmutable $date, CarbonImmutable $now, int $days): bool
    {
        if ($days >= 0) {
            return $date->gte($now) && $date->lte($now->addDays($days));
        }

        return $date->lte($now) && $date->gte($now->addDays($days));
    }

    private function parseDateForHighlight(mixed $value, string $timezone): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone($timezone);
        }

        if (is_string($value)) {
            try {
                return CarbonImmutable::parse($value, $timezone);
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     description: string|null,
     *     unit: string|null,
     *     dynamic: bool,
     *     align: string,
     *     sortable: bool,
     *     nulls: string|null,
     *     searchable: bool,
     *     toggleable: bool,
     *     hidden_by_default: bool,
     *     pinnable: bool,
     *     default_pin: string|null,
     *     resizable: bool,
     *     wrap: string,
     *     width: string|null,
     *     min_width: string|null,
     *     max_width: string|null,
     *     mobile_primary: bool,
     *     mobile_badge: bool,
     *     mobile_hidden: bool,
     *     priority: int|null,
     *     component: array{name: string, props: array<string, mixed>, interactions: list<mixed>},
     *     meta: array<string, mixed>,
     * }
     */
    public function toSchema(Request $request): array
    {
        $this->assertValidEditableConfiguration();

        $interactions = array_map(
            static fn (mixed $interaction): mixed => $interaction instanceof ComponentInteraction
                ? $interaction->toSchema()
                : $interaction,
            $this->component->interactions(),
        );

        $schema = [
            'key' => $this->key,
            'label' => $this->label,
            'description' => $this->description,
            'unit' => $this->unit,
            'dynamic' => $this->dynamic,
            'align' => $this->align->value,
            'sortable' => $this->isSortable(),
            'nulls' => $this->nulls?->value,
            'searchable' => $this->isSearchable(),
            'toggleable' => $this->toggleable,
            'hidden_by_default' => $this->hiddenByDefault,
            'pinnable' => $this->pinnable,
            'default_pin' => $this->defaultPin?->value,
            'resizable' => $this->resizable,
            'wrap' => $this->wrap->value,
            'width' => $this->width,
            'min_width' => $this->minWidth,
            'max_width' => $this->maxWidth,
            'mobile_primary' => $this->mobilePrimary,
            'mobile_badge' => $this->mobileBadge,
            'mobile_hidden' => $this->mobileHidden,
            'priority' => $this->priority,
            'component' => [
                'name' => $this->component->component(),
                'props' => $this->component->schemaProps($request),
                'interactions' => $interactions,
            ],
            'meta' => $this->meta,
        ];

        if ($this->comparisonRule !== null && ! $this->isSensitive()) {
            $schema['comparison'] = $this->comparisonRule->toSchema();
        }

        return $schema;
    }
}
