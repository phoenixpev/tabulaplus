<?php

declare(strict_types=1);

namespace Tabula\Imports;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Enums\ExecutionMode;
use Tabula\Exports\XlsxLookupSheet;
use Tabula\Support\ContainerConfig;

/**
 * Declarative per-table CSV/XLSX import configuration with tenant scope enforcement and resumable chunking.
 */
class ImportConfig
{
    /** @var list<string> */
    protected array $formats = ['csv'];

    protected ExecutionMode $mode = ExecutionMode::Auto;

    protected int $queueThreshold = 1000;

    protected int $chunkSize = 200;

    protected int $maxRows = 25000;

    protected int $maxFileSizeKb = 10240;

    protected bool $detectEncodingAndDelimiter = true;

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    /** @var array<string, mixed>|Closure|null */
    protected array|Closure|null $fillScope = null;

    /** @var list<ImportColumn> */
    protected array $columns = [];

    /** @var list<string> */
    protected array $upsertBy = [];

    protected ?Closure $handleRow = null;

    protected ?Closure $afterRow = null;

    protected ?string $queue = null;

    protected ?string $queueConnection = null;

    protected bool $includeExampleRow = true;

    /** @var list<XlsxLookupSheet|Closure> */
    protected array $lookupSheets = [];

    protected bool $includeRelationLookups = true;

    final protected function __construct()
    {
        $repo = ContainerConfig::config();

        if ($repo !== null) {
            $maxSize = $repo->get('tabula.imports.max_file_size_kb', 10240);

            if (is_numeric($maxSize)) {
                $this->maxFileSizeKb = max(1, (int) $maxSize);
            }

            $maxRows = $repo->get('tabula.imports.max_rows', 25000);

            if (is_numeric($maxRows)) {
                $this->maxRows = max(1, (int) $maxRows);
            }

            $threshold = $repo->get('tabula.imports.auto_queue_threshold', 1000);

            if (is_numeric($threshold)) {
                $this->queueThreshold = max(0, (int) $threshold);
            }
        }
    }

    public static function make(): static
    {
        return new static;
    }

    /**
     * @param  list<string>  $formats
     */
    public function formats(array $formats): static
    {
        $normalized = array_values(array_unique(array_filter(
            array_map(static fn (mixed $f): string => strtolower(trim((string) $f)), $formats),
            static fn (string $f): bool => $f !== '',
        )));

        if ($normalized !== []) {
            $this->formats = $normalized;
        }

        return $this;
    }

    public function mode(ExecutionMode $mode): static
    {
        $this->mode = $mode;

        return $this;
    }

    public function queueThreshold(int $threshold): static
    {
        $this->queueThreshold = max(0, $threshold);

        return $this;
    }

    public function chunkSize(int $size): static
    {
        $this->chunkSize = max(1, $size);

        return $this;
    }

    public function maxRows(int $maxRows): static
    {
        $this->maxRows = max(1, $maxRows);

        return $this;
    }

    public function maxFileSizeKb(int $maxFileSizeKb): static
    {
        $this->maxFileSizeKb = max(1, $maxFileSizeKb);

        return $this;
    }

    public function detectEncodingAndDelimiter(bool $enabled = true): static
    {
        $this->detectEncodingAndDelimiter = $enabled;

        return $this;
    }

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;
        $this->explicitAuthorize = true;

        return $this;
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->explicitAuthorize;
    }

    /**
     * @param  array<string, mixed>|Closure  $scope
     */
    public function fillScope(array|Closure $scope): static
    {
        $this->fillScope = $scope;

        return $this;
    }

    /**
     * @param  list<ImportColumn>  $columns
     */
    public function columns(array $columns): static
    {
        $this->columns = array_values($columns);

        return $this;
    }

    /**
     * @param  string|list<string>  $columns
     */
    public function upsertBy(string|array $columns): static
    {
        $items = is_array($columns) ? $columns : [$columns];
        $this->upsertBy = array_values(array_unique(array_filter(
            array_map('strval', $items),
            static fn (string $c): bool => $c !== '',
        )));

        return $this;
    }

    public function handleRow(Closure $callback): static
    {
        $this->handleRow = $callback;

        return $this;
    }

    /**
     * @param  Closure(Model, array<string, mixed>, Request, bool): mixed  $callback
     */
    public function afterRow(Closure $callback): static
    {
        $this->afterRow = $callback;

        return $this;
    }

    public function queue(?string $queue): static
    {
        $this->queue = $queue;

        return $this;
    }

    public function queueConnection(?string $connection): static
    {
        $this->queueConnection = $connection;

        return $this;
    }

    public function withTemplateExampleRow(bool $enabled = true): static
    {
        $this->includeExampleRow = $enabled;

        return $this;
    }

    /**
     * @param  XlsxLookupSheet|Closure(Request): (?XlsxLookupSheet)  $sheet
     */
    public function lookupSheet(XlsxLookupSheet|Closure $sheet): static
    {
        $this->lookupSheets[] = $sheet;

        return $this;
    }

    /**
     * @param  list<XlsxLookupSheet|Closure(Request): (?XlsxLookupSheet)>  $sheets
     */
    public function lookupSheets(array $sheets): static
    {
        foreach ($sheets as $sheet) {
            if ($sheet instanceof XlsxLookupSheet || $sheet instanceof Closure) {
                $this->lookupSheets[] = $sheet;
            }
        }

        return $this;
    }

    public function includeRelationLookups(bool $enabled = true): static
    {
        $this->includeRelationLookups = $enabled;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getFormats(): array
    {
        return $this->formats;
    }

    public function getMode(): ExecutionMode
    {
        return $this->mode;
    }

    public function getQueueThreshold(): int
    {
        return $this->queueThreshold;
    }

    public function getChunkSize(): int
    {
        return $this->chunkSize;
    }

    public function getMaxRows(): int
    {
        return $this->maxRows;
    }

    public function getMaxFileSizeKb(): int
    {
        return $this->maxFileSizeKb;
    }

    public function shouldDetectEncodingAndDelimiter(): bool
    {
        return $this->detectEncodingAndDelimiter;
    }

    /**
     * Clone this configuration with additional dynamic columns without mutating existing keys.
     *
     * @param  list<ImportColumn>  $extraColumns
     */
    public function withAddedColumns(array $extraColumns): static
    {
        if ($extraColumns === []) {
            return $this;
        }

        $clone = clone $this;
        $existingKeys = [];

        foreach ($clone->columns as $column) {
            $existingKeys[$column->getKey()] = true;
        }

        foreach ($extraColumns as $extra) {
            if (! isset($existingKeys[$extra->getKey()])) {
                $clone->columns[] = $extra;
                $existingKeys[$extra->getKey()] = true;
            }
        }

        return $clone;
    }

    /**
     * Clone this configuration appending an additional post-persistence hook.
     *
     * @param  list<Closure(Model, array<string, mixed>, Request, bool): mixed>  $hooks
     */
    public function withAppendedAfterRowHooks(array $hooks): static
    {
        if ($hooks === []) {
            return $this;
        }

        $clone = clone $this;
        $baseAfter = $clone->afterRow;

        $clone->afterRow = static function (Model $model, array $validatedRow, Request $request, bool $wasRecentlyCreated) use ($baseAfter, $hooks): void {
            if ($baseAfter !== null) {
                $baseAfter($model, $validatedRow, $request, $wasRecentlyCreated);
            }

            foreach ($hooks as $hook) {
                $hook($model, $validatedRow, $request, $wasRecentlyCreated);
            }
        };

        return $clone;
    }

    /**
     * @return list<ImportColumn>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /**
     * @return list<string>
     */
    public function getUpsertBy(): array
    {
        return $this->upsertBy;
    }

    public function getHandleRow(): ?Closure
    {
        return $this->handleRow;
    }

    public function getAfterRow(): ?Closure
    {
        return $this->afterRow;
    }

    public function getQueue(): ?string
    {
        return $this->queue;
    }

    public function getQueueConnection(): ?string
    {
        return $this->queueConnection;
    }

    public function shouldIncludeExampleRow(): bool
    {
        return $this->includeExampleRow;
    }

    public function shouldIncludeRelationLookups(): bool
    {
        return $this->includeRelationLookups;
    }

    public function isAuthorized(Request $request): bool
    {
        if (is_bool($this->authorize)) {
            return $this->authorize;
        }

        $reflection = new ReflectionFunction($this->authorize);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) ($this->authorize)();
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) ($this->authorize)($request->user(), $request);
        }

        return (bool) ($this->authorize)($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveFillScope(Request $request): array
    {
        if ($this->fillScope === null) {
            return [];
        }

        $resolved = $this->fillScope instanceof Closure
            ? ($this->fillScope)($request)
            : $this->fillScope;

        return is_array($resolved) ? $resolved : [];
    }

    /**
     * @return list<XlsxLookupSheet>
     */
    public function resolveLookupSheets(Request $request): array
    {
        $resolved = [];

        foreach ($this->lookupSheets as $sheet) {
            $candidate = $sheet instanceof Closure ? $sheet($request) : $sheet;

            if ($candidate instanceof XlsxLookupSheet) {
                $resolved[] = $candidate;
            }
        }

        return $resolved;
    }

    /**
     * @return list<array{key: string, label: string, required: bool, default: mixed}>
     */
    public function toColumnsSchema(): array
    {
        return array_map(
            static fn (ImportColumn $col): array => $col->toSchema(),
            $this->columns,
        );
    }

    /**
     * @return array{
     *     formats: list<string>,
     *     max_rows: int,
     *     max_file_size_kb: int,
     *     columns: list<array{key: string, label: string, required: bool, default: mixed}>,
     * }
     */
    public function toSchema(): array
    {
        return [
            'formats' => $this->formats,
            'max_rows' => $this->maxRows,
            'max_file_size_kb' => $this->maxFileSizeKb,
            'columns' => $this->toColumnsSchema(),
        ];
    }
}
