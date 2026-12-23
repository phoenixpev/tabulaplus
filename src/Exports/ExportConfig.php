<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Enums\ExecutionMode;
use Tabula\Enums\XlsxMultiSelectMode;
use Tabula\Exports\Governance\ExportGovernanceConfig;
use Tabula\Exports\Pdf\PdfBrandConfig;
use Tabula\Support\ContainerConfig;

/**
 * Per-table declarative export configuration for formats, execution mode, authorization, headers, watermarks, and sanitization.
 */
class ExportConfig
{
    /** @var array<string, string> */
    protected array $formats = ['csv' => 'CSV (.csv)'];

    protected string|Closure|null $filename = null;

    protected ExecutionMode $mode = ExecutionMode::Auto;

    protected int $queueThreshold = 2000;

    protected int $chunkSize = 1000;

    protected int $maxRows = 100000;

    protected ?string $queue = null;

    protected ?string $queueConnection = null;

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected bool $allowColumnSelection = true;

    protected bool $allowScopeSelection = true;

    protected bool $withMetadataHeader = false;

    protected string|Closure|null $watermark = null;

    protected string|Closure|null $password = null;

    protected bool $sanitizeFormulas = true;

    /** @var list<XlsxLookupSheet|Closure> */
    protected array $lookupSheets = [];

    protected bool $includeRelationLookups = true;

    protected ?ExportGovernanceConfig $governance = null;

    protected bool $governanceDisabled = false;

    protected ?ScheduledReportConfig $scheduledReportConfig = null;

    protected XlsxMultiSelectMode $multiSelectMode = XlsxMultiSelectMode::Delimited;

    /** @var list<XlsxMultiSelectMode> */
    protected array $allowedMultiSelectModes = [];

    /** @var list<XlsxChildSheet|Closure> */
    protected array $childSheets = [];

    protected bool $freezeHeaderRow = false;

    protected bool $autoFilter = false;

    protected string $csvChildSheetFallback = 'delimited';

    protected string $onMatrixOverflow = 'fallback';

    protected bool $includePeriodComparison = false;

    protected PdfBrandConfig|Closure|null $pdfBrandConfig = null;

    protected string $fxExportMode = 'both';

    final protected function __construct()
    {
        $repo = ContainerConfig::config();

        if ($repo !== null) {
            $defaultFormat = $repo->get('tabula.exports.default_format', 'csv');

            if (is_string($defaultFormat) && $defaultFormat !== '') {
                $this->formats([$defaultFormat]);
            }

            $modeVal = $repo->get('tabula.exports.mode', 'auto');

            if (is_string($modeVal)) {
                $this->mode = ExecutionMode::tryFrom($modeVal) ?? ExecutionMode::Auto;
            }

            $threshold = $repo->get('tabula.exports.auto_queue_threshold', 2000);

            if (is_numeric($threshold)) {
                $this->queueThreshold = max(0, (int) $threshold);
            }

            $chunk = $repo->get('tabula.exports.chunk_size', 1000);

            if (is_numeric($chunk)) {
                $this->chunkSize = max(1, (int) $chunk);
            }

            $max = $repo->get('tabula.exports.max_rows', 100000);

            if (is_numeric($max)) {
                $this->maxRows = max(1, (int) $max);
            }

            $this->sanitizeFormulas = $repo->get('tabula.exports.sanitize_formulas', true) === true;

            $queue = $repo->get('tabula.exports.queue.queue');

            if (is_string($queue) && $queue !== '') {
                $this->queue = $queue;
            }

            $conn = $repo->get('tabula.exports.queue.connection');

            if (is_string($conn) && $conn !== '') {
                $this->queueConnection = $conn;
            }
        }
    }

    public static function make(): static
    {
        return new static;
    }

    /**
     * @param  list<string>|array<string, string>  $formats
     */
    public function formats(array $formats): static
    {
        $normalized = [];

        foreach ($formats as $key => $value) {
            if (is_int($key)) {
                $formatKey = strtolower(trim((string) $value));

                if ($formatKey !== '') {
                    $normalized[$formatKey] = $this->defaultFormatLabel($formatKey);
                }
            } else {
                $formatKey = strtolower(trim((string) $key));

                if ($formatKey !== '') {
                    $normalized[$formatKey] = (string) $value;
                }
            }
        }

        if ($normalized !== []) {
            $this->formats = $normalized;
        }

        return $this;
    }

    public function filename(string|Closure $filename): static
    {
        $this->filename = $filename;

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

    public function allowColumnSelection(bool $allow = true): static
    {
        $this->allowColumnSelection = $allow;

        return $this;
    }

    public function allowScopeSelection(bool $allow = true): static
    {
        $this->allowScopeSelection = $allow;

        return $this;
    }

    public function withMetadataHeader(bool $enabled = true): static
    {
        $this->withMetadataHeader = $enabled;

        return $this;
    }

    public function watermark(string|Closure|null $watermark): static
    {
        $this->watermark = $watermark;

        return $this;
    }

    public function password(string|Closure|null $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function sanitizeFormulas(bool $enabled = true): static
    {
        $this->sanitizeFormulas = $enabled;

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

    public function governance(ExportGovernanceConfig $config): static
    {
        $this->governance = $config;
        $this->governanceDisabled = false;

        return $this;
    }

    public function withoutGovernance(): static
    {
        $this->governance = null;
        $this->governanceDisabled = true;

        return $this;
    }

    public function getGovernance(): ?ExportGovernanceConfig
    {
        return $this->governance;
    }

    public function isGovernanceDisabled(): bool
    {
        return $this->governanceDisabled;
    }

    public function selfServiceSchedules(ScheduledReportConfig|bool $config = true): static
    {
        if ($config === false) {
            $this->scheduledReportConfig = null;
        } elseif ($config === true) {
            $this->scheduledReportConfig = ScheduledReportConfig::make();
        } else {
            $this->scheduledReportConfig = $config;
        }

        return $this;
    }

    public function getScheduledReportConfig(): ?ScheduledReportConfig
    {
        return $this->scheduledReportConfig;
    }

    public function multiSelectMode(XlsxMultiSelectMode $mode): static
    {
        $this->multiSelectMode = $mode;

        return $this;
    }

    /**
     * @param  list<XlsxMultiSelectMode|string>  $modes
     */
    public function allowMultiSelectModeSelection(array $modes): static
    {
        $resolved = [];
        $seen = [];

        foreach ($modes as $mode) {
            $enum = $mode instanceof XlsxMultiSelectMode
                ? $mode
                : XlsxMultiSelectMode::from((string) $mode);

            if (! isset($seen[$enum->value])) {
                $seen[$enum->value] = true;
                $resolved[] = $enum;
            }
        }

        $this->allowedMultiSelectModes = $resolved;

        return $this;
    }

    /**
     * @param  XlsxChildSheet|Closure(Request): (?XlsxChildSheet)  $sheet
     */
    public function childSheet(XlsxChildSheet|Closure $sheet): static
    {
        $this->childSheets[] = $sheet;

        return $this;
    }

    /**
     * @param  list<XlsxChildSheet|Closure(Request): (?XlsxChildSheet)>  $sheets
     */
    public function childSheets(array $sheets): static
    {
        foreach ($sheets as $sheet) {
            if ($sheet instanceof XlsxChildSheet || $sheet instanceof Closure) {
                $this->childSheets[] = $sheet;
            }
        }

        return $this;
    }

    public function freezeHeaderRow(bool $enabled = true): static
    {
        $this->freezeHeaderRow = $enabled;

        return $this;
    }

    public function autoFilter(bool $enabled = true): static
    {
        $this->autoFilter = $enabled;

        return $this;
    }

    /**
     * @param  'delimited'|'omit'|'reject'  $strategy
     */
    public function csvChildSheetFallback(string $strategy = 'delimited'): static
    {
        if (! in_array($strategy, ['delimited', 'omit', 'reject'], true)) {
            throw new InvalidArgumentException("ExportConfig csvChildSheetFallback must be 'delimited', 'omit', or 'reject'; [{$strategy}] given.");
        }

        $this->csvChildSheetFallback = $strategy;

        return $this;
    }

    /**
     * @param  'fallback'|'throw'  $strategy
     */
    public function onMatrixOverflow(string $strategy = 'fallback'): static
    {
        if (! in_array($strategy, ['fallback', 'throw'], true)) {
            throw new InvalidArgumentException("ExportConfig onMatrixOverflow must be 'fallback' or 'throw'; [{$strategy}] given.");
        }

        $this->onMatrixOverflow = $strategy;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getFormatKeys(): array
    {
        return array_keys($this->formats);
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

    public function getQueue(): ?string
    {
        return $this->queue;
    }

    public function getQueueConnection(): ?string
    {
        return $this->queueConnection;
    }

    public function allowsColumnSelection(): bool
    {
        return $this->allowColumnSelection;
    }

    public function allowsScopeSelection(): bool
    {
        return $this->allowScopeSelection;
    }

    public function hasMetadataHeader(): bool
    {
        return $this->withMetadataHeader;
    }

    public function shouldSanitizeFormulas(): bool
    {
        return $this->sanitizeFormulas;
    }

    public function shouldIncludeRelationLookups(): bool
    {
        return $this->includeRelationLookups;
    }

    public function includePeriodComparison(bool $include = true): static
    {
        $this->includePeriodComparison = $include;

        return $this;
    }

    public function shouldIncludePeriodComparison(): bool
    {
        return $this->includePeriodComparison;
    }

    /**
     * @param  bool|Closure(PdfBrandConfig): (PdfBrandConfig|void)|Closure(Request): (?PdfBrandConfig)|PdfBrandConfig  $config
     */
    public function pdf(bool|Closure|PdfBrandConfig $config = true): static
    {
        if ($config === false) {
            $this->pdfBrandConfig = null;

            return $this;
        }

        if ($config === true) {
            if (! $this->pdfBrandConfig instanceof PdfBrandConfig) {
                $this->pdfBrandConfig = PdfBrandConfig::fromConfig();
            }

            return $this;
        }

        if ($config instanceof Closure) {
            $reflection = new ReflectionFunction($config);
            $params = $reflection->getParameters();
            $firstType = $params[0]?->getType() ?? null;

            if ($firstType instanceof ReflectionNamedType && is_a($firstType->getName(), PdfBrandConfig::class, true)) {
                $instance = $this->pdfBrandConfig instanceof PdfBrandConfig
                    ? clone $this->pdfBrandConfig
                    : PdfBrandConfig::fromConfig();
                $returned = $config($instance);
                $this->pdfBrandConfig = $returned instanceof PdfBrandConfig ? $returned : $instance;

                return $this;
            }

            $this->pdfBrandConfig = $config;

            return $this;
        }

        $this->pdfBrandConfig = $config;

        return $this;
    }

    public function getPdfBrandConfig(): PdfBrandConfig|Closure|null
    {
        return $this->pdfBrandConfig;
    }

    public function resolvePdfBrandConfig(Request $request): ?PdfBrandConfig
    {
        if ($this->pdfBrandConfig instanceof Closure) {
            $resolved = ($this->pdfBrandConfig)($request);

            return $resolved instanceof PdfBrandConfig ? $resolved : null;
        }

        return $this->pdfBrandConfig;
    }

    /**
     * @param  'both'|'converted_only'|'native_only'  $mode
     */
    public function fxExportMode(string $mode = 'both'): static
    {
        $normalized = strtolower(trim($mode));

        if (! in_array($normalized, ['both', 'converted_only', 'native_only'], true)) {
            throw new InvalidArgumentException(
                "ExportConfig fxExportMode must be 'both', 'converted_only', or 'native_only'; [{$mode}] given.",
            );
        }

        $this->fxExportMode = $normalized;

        return $this;
    }

    public function getFxExportMode(): string
    {
        return $this->fxExportMode;
    }

    public function getMultiSelectMode(): XlsxMultiSelectMode
    {
        return $this->multiSelectMode;
    }

    /**
     * @return list<XlsxMultiSelectMode>
     */
    public function getAllowedMultiSelectModes(): array
    {
        return $this->allowedMultiSelectModes;
    }

    /**
     * @return list<string>
     */
    public function getAllowedMultiSelectModeValues(): array
    {
        if ($this->allowedMultiSelectModes !== []) {
            return array_map(static fn (XlsxMultiSelectMode $mode): string => $mode->value, $this->allowedMultiSelectModes);
        }

        return [$this->multiSelectMode->value];
    }

    public function hasChildSheets(): bool
    {
        return $this->childSheets !== [];
    }

    /**
     * @return list<XlsxChildSheet>
     */
    public function resolveChildSheets(Request $request): array
    {
        $resolved = [];

        foreach ($this->childSheets as $sheet) {
            $candidate = $sheet instanceof Closure ? $sheet($request) : $sheet;

            if ($candidate instanceof XlsxChildSheet) {
                $resolved[] = $candidate;
            }
        }

        return $resolved;
    }

    public function shouldFreezeHeaderRow(): bool
    {
        return $this->freezeHeaderRow;
    }

    public function shouldAutoFilter(): bool
    {
        return $this->autoFilter;
    }

    public function getCsvChildSheetFallback(): string
    {
        return $this->csvChildSheetFallback;
    }

    public function getOnMatrixOverflow(): string
    {
        return $this->onMatrixOverflow;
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

    public function resolveFilename(Request $request, string $tableName = 'export'): string
    {
        $base = null;

        if ($this->filename instanceof Closure) {
            $resolved = ($this->filename)($request);
            $base = is_string($resolved) && $resolved !== '' ? $resolved : null;
        } elseif (is_string($this->filename) && $this->filename !== '') {
            $base = $this->filename;
        }

        $name = $base ?? "{$tableName}-".now()->format('Y-m-d');
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($name));

        return is_string($clean) && $clean !== '' ? $clean : 'export';
    }

    public function resolveWatermark(Request $request): ?string
    {
        if ($this->watermark instanceof Closure) {
            $val = ($this->watermark)($request);

            return is_string($val) && $val !== '' ? $val : null;
        }

        return is_string($this->watermark) && $this->watermark !== '' ? $this->watermark : null;
    }

    public function resolvePassword(Request $request): ?string
    {
        if ($this->password instanceof Closure) {
            $val = ($this->password)($request);

            return is_string($val) && $val !== '' ? $val : null;
        }

        return is_string($this->password) && $this->password !== '' ? $this->password : null;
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
     * @return list<array{key: string, label: string}>
     */
    public function toFormatsSchema(): array
    {
        $items = [];

        foreach ($this->formats as $key => $label) {
            $items[] = [
                'key' => $key,
                'label' => $label,
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>|null  $governanceSchema
     * @return array{
     *     formats: list<array{key: string, label: string}>,
     *     allow_column_selection: bool,
     *     allow_scope_selection: bool,
     *     governance?: array<string, mixed>,
     *     xlsx_layouts?: list<array{key: string, label: string, description: string}>,
     *     default_xlsx_layout?: string,
     *     pdf?: array{default_paper: string, default_orientation: string, allow_orientation_selection: bool, max_rows: int},
     * }
     */
    public function toSchema(?Request $request = null, ?array $governanceSchema = null): array
    {
        $schema = [
            'formats' => $this->toFormatsSchema(),
            'allow_column_selection' => $this->allowColumnSelection,
            'allow_scope_selection' => $this->allowScopeSelection,
        ];

        if ($governanceSchema !== null) {
            $schema['governance'] = $governanceSchema;
        }

        if ($this->allowedMultiSelectModes !== []) {
            $layouts = [];

            foreach ($this->allowedMultiSelectModes as $mode) {
                $layouts[] = [
                    'key' => $mode->value,
                    'label' => trans("tabula::tabula.exports.layouts.{$mode->value}"),
                    'description' => trans("tabula::tabula.exports.layout_descriptions.{$mode->value}"),
                ];
            }

            $schema['xlsx_layouts'] = $layouts;
        }

        if ($this->multiSelectMode !== XlsxMultiSelectMode::Delimited || $this->allowedMultiSelectModes !== []) {
            $schema['default_xlsx_layout'] = $this->multiSelectMode->value;
        }

        if (array_key_exists('pdf', $this->formats)) {
            $resolvedPdf = $request !== null
                ? $this->resolvePdfBrandConfig($request)
                : ($this->pdfBrandConfig instanceof PdfBrandConfig ? $this->pdfBrandConfig : null);
            $pdfBrand = $resolvedPdf ?? PdfBrandConfig::fromConfig();
            $hardMaxRows = ContainerConfig::int('tabula.exports.drivers.pdf.hard_max_rows', 25000, min: 1);
            $pdfSchema = $pdfBrand->toSchema();
            $pdfSchema['max_rows'] = min($pdfSchema['max_rows'], $hardMaxRows);
            $schema['pdf'] = $pdfSchema;
        }

        return $schema;
    }

    private function defaultFormatLabel(string $key): string
    {
        return match ($key) {
            'csv' => 'CSV (.csv)',
            'xlsx' => 'Excel (.xlsx)',
            'pdf' => 'PDF (.pdf)',
            default => Str::upper($key),
        };
    }
}
