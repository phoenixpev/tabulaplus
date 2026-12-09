<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Support\ContainerConfig;

/**
 * Fluent builder and configuration spec for normalized 1:N companion worksheets (Rel_*).
 */
final class XlsxChildSheet
{
    /** @var list<string> */
    private const array VALID_LINK_MODES = ['workbook', 'workbook_or_scoped_db'];

    /** @var list<string> */
    private const array VALID_SYNC_MODES = ['replace', 'append', 'upsert'];

    private const int HARD_MAX_VALIDATION_ROWS = 100000;

    private string $sheetName;

    private string $label;

    private ?string $parentKeyColumn = null;

    private ?string $parentKeyHeader = null;

    private string $parentLinkMode = 'workbook';

    /** @var list<XlsxChildColumn> */
    private array $columns = [];

    private string $syncMode = 'replace';

    /** @var list<string> */
    private array $upsertBy = [];

    private bool $pruneMissing = false;

    private ?Closure $exportQuery = null;

    /** @var array<string, mixed>|Closure */
    private array|Closure $createDefaults = [];

    /** @var array<string, mixed>|Closure */
    private array|Closure $fillScope = [];

    private int $maxValidationRows;

    private bool $includeExampleRow = true;

    private ?string $simpleValueAttribute = null;

    private function __construct(
        private readonly string $key,
        private readonly string $relation,
        ?string $sheetName = null,
    ) {
        if (trim($key) === '') {
            throw new InvalidArgumentException('XlsxChildSheet key must not be empty.');
        }

        if (trim($relation) === '') {
            throw new InvalidArgumentException('XlsxChildSheet relation must not be empty.');
        }

        $this->sheetName = self::sanitizeSheetName($sheetName ?? 'Rel_'.Str::studly($key));
        $this->label = Str::headline($key);
        $this->maxValidationRows = max(
            1,
            min(
                self::HARD_MAX_VALIDATION_ROWS,
                ContainerConfig::int('tabula.exports.xlsx.max_validation_rows', 1000, 1),
            ),
        );
    }

    public static function make(string $key, string $relation, ?string $sheetName = null): self
    {
        return new self($key, $relation, $sheetName);
    }

    /**
     * Shorthand for a 2-column child sheet (Parent Key + Value) backed by a Ref_* dropdown.
     */
    public static function fromValues(
        string $key,
        string $relation,
        string $attribute,
        ?string $sheetName = null,
        ?XlsxLookupSheet $lookupSheet = null,
    ): self {
        $column = XlsxChildColumn::make($attribute, Str::headline($attribute))->required();

        if ($lookupSheet !== null) {
            $column->lookupSheet($lookupSheet);
        }

        $sheet = new self($key, $relation, $sheetName);
        $sheet->simpleValueAttribute = $attribute;
        $sheet->columns([$column]);

        return $sheet;
    }

    public function sheetName(string $sheetName): self
    {
        $this->sheetName = self::sanitizeSheetName($sheetName);

        return $this;
    }

    public function withSheetName(string $sheetName): self
    {
        $clone = clone $this;
        $clone->sheetName = self::sanitizeSheetName($sheetName);

        return $clone;
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function parentKey(string $columnKey, ?string $header = null): self
    {
        if (trim($columnKey) === '') {
            throw new InvalidArgumentException('XlsxChildSheet parentKey columnKey must not be empty.');
        }

        $this->parentKeyColumn = trim($columnKey);
        $this->parentKeyHeader = $header !== null && trim($header) !== '' ? trim($header) : null;

        return $this;
    }

    /**
     * @param  'workbook'|'workbook_or_scoped_db'  $mode
     */
    public function parentLinkMode(string $mode = 'workbook'): self
    {
        if (! in_array($mode, self::VALID_LINK_MODES, true)) {
            throw new InvalidArgumentException("XlsxChildSheet parentLinkMode must be 'workbook' or 'workbook_or_scoped_db', [{$mode}] given.");
        }

        $this->parentLinkMode = $mode;

        return $this;
    }

    public function allowExistingParentsInScope(bool $enabled = true): self
    {
        $this->parentLinkMode = $enabled ? 'workbook_or_scoped_db' : 'workbook';

        return $this;
    }

    /**
     * @param  list<XlsxChildColumn>  $columns
     */
    public function columns(array $columns): self
    {
        $validated = [];

        foreach ($columns as $column) {
            if (! $column instanceof XlsxChildColumn) {
                throw new InvalidArgumentException('XlsxChildSheet::columns() expects instances of '.XlsxChildColumn::class.'.');
            }

            $validated[] = $column;
        }

        $this->columns = $validated;

        return $this;
    }

    /**
     * @param  list<XlsxChildColumn>  $columns
     */
    public function withColumns(array $columns): self
    {
        $clone = clone $this;

        return $clone->columns($columns);
    }

    /**
     * @param  'replace'|'append'|'upsert'  $mode
     */
    public function syncMode(string $mode = 'replace'): self
    {
        if (! in_array($mode, self::VALID_SYNC_MODES, true)) {
            throw new InvalidArgumentException("XlsxChildSheet syncMode must be 'replace', 'append', or 'upsert'; [{$mode}] given.");
        }

        $this->syncMode = $mode;

        return $this;
    }

    /**
     * @param  string|list<string>  $columns
     */
    public function upsertBy(string|array $columns): self
    {
        $items = is_array($columns) ? $columns : [$columns];
        $this->upsertBy = array_values(array_unique(array_filter(
            array_map(static fn (mixed $col): string => trim((string) $col), $items),
            static fn (string $col): bool => $col !== '',
        )));

        return $this;
    }

    public function pruneMissing(bool $prune = true): self
    {
        $this->pruneMissing = $prune;

        return $this;
    }

    /**
     * @param  Closure(Builder<Model>, Request): void  $scope
     */
    public function exportQuery(Closure $scope): self
    {
        $this->exportQuery = $scope;

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure  $defaults
     */
    public function createDefaults(array|Closure $defaults): self
    {
        $this->createDefaults = $defaults;

        return $this;
    }

    /**
     * @param  array<string, mixed>|Closure  $scope
     */
    public function fillScope(array|Closure $scope): self
    {
        $this->fillScope = $scope;

        return $this;
    }

    public function maxValidationRows(int $rows = 2000): self
    {
        $this->maxValidationRows = max(1, min($rows, self::HARD_MAX_VALIDATION_ROWS));

        return $this;
    }

    public function includeExampleRow(bool $enabled = true): self
    {
        $this->includeExampleRow = $enabled;

        return $this;
    }

    public static function sanitizeSheetName(string $sheetName): string
    {
        $cleaned = str_replace(['[', ']', ':', '*', '?', '/', '\\'], '', $sheetName);
        $cleaned = trim($cleaned, " \t\n\r\0\x0B'");

        if ($cleaned === '') {
            $cleaned = 'Items';
        }

        if (strcasecmp($cleaned, 'History') === 0 || ! str_starts_with($cleaned, 'Rel_')) {
            $cleaned = 'Rel_'.$cleaned;
        }

        $truncated = mb_substr($cleaned, 0, 31, 'UTF-8');
        $truncated = rtrim($truncated, " \t\n\r\0\x0B'");

        return $truncated !== '' && $truncated !== 'Rel_' ? $truncated : 'Rel_Items';
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getRelation(): string
    {
        return $this->relation;
    }

    public function getSheetName(): string
    {
        return $this->sheetName;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getParentKeyColumn(): ?string
    {
        return $this->parentKeyColumn;
    }

    public function getParentKeyHeader(): ?string
    {
        return $this->parentKeyHeader;
    }

    public function resolveParentKeyHeader(string $fallbackColumnKey, ?string $primaryHeaderLabel = null): string
    {
        if ($this->parentKeyHeader !== null && $this->parentKeyHeader !== '') {
            return $this->parentKeyHeader;
        }

        if ($primaryHeaderLabel !== null && $primaryHeaderLabel !== '') {
            return $primaryHeaderLabel;
        }

        return Str::headline($this->parentKeyColumn ?? $fallbackColumnKey);
    }

    public function getParentLinkMode(): string
    {
        return $this->parentLinkMode;
    }

    /**
     * @return list<XlsxChildColumn>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    public function getSyncMode(): string
    {
        return $this->syncMode;
    }

    /**
     * @return list<string>
     */
    public function getUpsertBy(): array
    {
        return $this->upsertBy;
    }

    public function shouldPruneMissing(): bool
    {
        return $this->pruneMissing;
    }

    public function getExportQuery(): ?Closure
    {
        return $this->exportQuery;
    }

    public function getMaxValidationRows(): int
    {
        return $this->maxValidationRows;
    }

    public function shouldIncludeExampleRow(): bool
    {
        return $this->includeExampleRow;
    }

    public function getSimpleValueAttribute(): ?string
    {
        return $this->simpleValueAttribute;
    }

    public function isSimpleValuesSheet(): bool
    {
        return $this->simpleValueAttribute !== null && count($this->columns) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveCreateDefaults(Request $request, ?Model $parent = null): array
    {
        if (is_array($this->createDefaults)) {
            return $this->createDefaults;
        }

        return $this->invokeAttributesClosure($this->createDefaults, $request, $parent);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveFillScope(Request $request, ?Model $parent = null): array
    {
        if (is_array($this->fillScope)) {
            return $this->fillScope;
        }

        return $this->invokeAttributesClosure($this->fillScope, $request, $parent);
    }

    /**
     * @return array<string, mixed>
     */
    private function invokeAttributesClosure(Closure $callback, Request $request, ?Model $parent): array
    {
        $params = (new ReflectionFunction($callback))->getParameters();

        if ($params === []) {
            $result = $callback();
        } elseif (count($params) === 1) {
            $first = $params[0];
            $firstType = $first->getType();
            $isRequest = ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), Request::class, true))
                || ($firstType === null && in_array($first->getName(), ['request', 'req'], true));
            $result = $isRequest ? $callback($request) : $callback($parent);
        } else {
            $first = $params[0];
            $firstType = $first->getType();
            $isRequest = ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), Request::class, true))
                || ($firstType === null && in_array($first->getName(), ['request', 'req'], true));
            $result = $isRequest ? $callback($request, $parent) : $callback($parent, $request);
        }

        return is_array($result) ? $result : [];
    }
}
