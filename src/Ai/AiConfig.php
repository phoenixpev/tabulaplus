<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Support\ContainerConfig;

/**
 * Fluent per-table configuration for opt-in schema-constrained AI capabilities, guardrails, privacy, and caching.
 */
class AiConfig
{
    public const int HARD_MAX_DRILL_DOWN_CANDIDATES = 20;

    protected ?string $driver = null;

    protected bool $query = true;

    protected bool $summarize = false;

    protected bool $importAssist = false;

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected bool|Closure|null $authorizeQuery = null;

    protected bool|Closure|null $authorizeSummarize = null;

    protected bool|Closure|null $authorizeImportAssist = null;

    protected ?string $throttle = null;

    protected ?int $dailyLimit = null;

    protected int $maxPromptLength = 500;

    protected int $maxOutputTokens = 1024;

    protected int $cacheTtlSeconds = 300;

    protected bool $explicitCacheTtlSeconds = false;

    protected int $summaryCacheTtlSeconds = 120;

    protected bool $explicitSummaryCacheTtlSeconds = false;

    protected ?string $cacheStore = null;

    /** @var list<string> */
    protected array $excludedColumns = [];

    /** @var list<string> */
    protected array $excludedFilters = [];

    protected int $maxEnumOptions = 50;

    protected bool $allowRowSample = false;

    protected int $maxSampleRows = 5;

    protected ?Closure $redactSampleRow = null;

    protected bool $allowImportSampleValues = false;

    protected int $maxImportSampleValues = 3;

    protected string $mergeMode = 'merge';

    /** @var list<string> */
    protected array $examplePrompts = [];

    protected ?string $systemContext = null;

    protected bool $rowDrillDown = false;

    /** @var 'auto'|'enabled'|'disabled' */
    protected string $rowDrillDownLinkBusMode = 'auto';

    /** @var array<string, string> */
    protected array $rowDrillDownLinkedTables = [];

    /** @var array<string, string> */
    protected array $rowDrillDownDetailTabs = [];

    /** @var array<string, string> */
    protected array $rowDrillDownSubTables = [];

    /** @var list<string>|null */
    protected ?array $rowDrillDownSummaryColumns = null;

    protected int $rowDrillDownCandidateLimit = 10;

    protected bool|Closure|null $authorizeRowDrillDown = null;

    final protected function __construct()
    {
        $repo = ContainerConfig::config();

        if ($repo !== null) {
            $maxPrompt = $repo->get('tabula.ai.max_prompt_length', 500);
            if (is_numeric($maxPrompt)) {
                $this->maxPromptLength = max(20, min(2000, (int) $maxPrompt));
            }

            $maxTokens = $repo->get('tabula.ai.max_output_tokens', 1024);
            if (is_numeric($maxTokens)) {
                $this->maxOutputTokens = max(128, min(4096, (int) $maxTokens));
            }

            $cacheTtl = $repo->get('tabula.ai.cache_ttl_seconds', 300);
            if (is_numeric($cacheTtl)) {
                $this->cacheTtlSeconds = max(0, (int) $cacheTtl);
            }

            $summaryTtl = $repo->get('tabula.ai.summary_cache_ttl_seconds', 120);
            if (is_numeric($summaryTtl)) {
                $this->summaryCacheTtlSeconds = max(0, (int) $summaryTtl);
            }

            $store = $repo->get('tabula.ai.cache_store');
            if (is_string($store) && $store !== '') {
                $this->cacheStore = $store;
            } else {
                $fallbackStore = $repo->get('tabula.cache.store');
                $this->cacheStore = is_string($fallbackStore) && $fallbackStore !== '' ? $fallbackStore : null;
            }

            $dailyLimit = $repo->get('tabula.ai.daily_limit');
            if (is_numeric($dailyLimit) && (int) $dailyLimit > 0) {
                $this->dailyLimit = (int) $dailyLimit;
            }

            $candidateLimit = $repo->get('tabula.ai.row_drill_down_candidate_limit', 10);
            if (is_numeric($candidateLimit)) {
                $this->rowDrillDownCandidateLimit = max(1, min(self::HARD_MAX_DRILL_DOWN_CANDIDATES, (int) $candidateLimit));
            }
        }
    }

    public static function make(): static
    {
        return new static;
    }

    public function driver(?string $driver): static
    {
        $this->driver = is_string($driver) && trim($driver) !== '' ? trim($driver) : null;

        return $this;
    }

    public function query(bool $enabled = true): static
    {
        $this->query = $enabled;

        return $this;
    }

    public function summarize(bool $enabled = true): static
    {
        $this->summarize = $enabled;

        return $this;
    }

    public function importAssist(bool $enabled = true): static
    {
        $this->importAssist = $enabled;

        return $this;
    }

    public function rowDrillDown(bool $enabled = true): static
    {
        $this->rowDrillDown = $enabled;

        return $this;
    }

    /**
     * @param  bool|array<int|string, string>  $enabledOrTargets
     */
    public function rowDrillDownLinkBus(bool|array $enabledOrTargets = true): static
    {
        if ($enabledOrTargets === false) {
            $this->rowDrillDownLinkBusMode = 'disabled';
            $this->rowDrillDownLinkedTables = [];

            return $this;
        }

        $this->rowDrillDownLinkBusMode = 'enabled';

        if (is_array($enabledOrTargets)) {
            $this->rowDrillDownLinkedTables = $this->normalizeLabeledKeyMap(
                $enabledOrTargets,
                '/^[a-zA-Z0-9_-]{1,64}$/',
            );
        }

        return $this;
    }

    /**
     * @param  array<int|string, string>  $tabs
     */
    public function rowDrillDownDetailTabs(array $tabs): static
    {
        $this->rowDrillDownDetailTabs = $this->normalizeLabeledKeyMap(
            $tabs,
            '/^[a-zA-Z0-9_.:-]{1,64}$/',
        );

        return $this;
    }

    /**
     * @param  array<int|string, string>  $subTables
     */
    public function rowDrillDownSubTables(array $subTables): static
    {
        $this->rowDrillDownSubTables = $this->normalizeLabeledKeyMap(
            $subTables,
            '/^[a-zA-Z0-9_.:-]{1,64}$/',
        );

        return $this;
    }

    /**
     * @param  list<string>|null  $keys
     */
    public function rowDrillDownSummaryColumns(?array $keys): static
    {
        if ($keys === null) {
            $this->rowDrillDownSummaryColumns = null;

            return $this;
        }

        $sanitized = [];

        foreach ($keys as $key) {
            if (! is_scalar($key)) {
                continue;
            }

            $str = trim((string) $key);

            if ($str === '' || in_array($str, $sanitized, true)) {
                continue;
            }

            $sanitized[] = $str;

            if (count($sanitized) >= 4) {
                break;
            }
        }

        $this->rowDrillDownSummaryColumns = $sanitized;

        return $this;
    }

    public function rowDrillDownCandidateLimit(int $limit): static
    {
        $this->rowDrillDownCandidateLimit = max(1, min(self::HARD_MAX_DRILL_DOWN_CANDIDATES, $limit));

        return $this;
    }

    public function authorizeRowDrillDown(bool|Closure $callback): static
    {
        $this->authorizeRowDrillDown = $callback;

        return $this;
    }

    public function authorize(bool|Closure $callback): static
    {
        $this->authorize = $callback;
        $this->explicitAuthorize = true;

        return $this;
    }

    public function authorizeQuery(bool|Closure $callback): static
    {
        $this->authorizeQuery = $callback;

        return $this;
    }

    public function authorizeSummarize(bool|Closure $callback): static
    {
        $this->authorizeSummarize = $callback;

        return $this;
    }

    public function authorizeImportAssist(bool|Closure $callback): static
    {
        $this->authorizeImportAssist = $callback;

        return $this;
    }

    public function throttle(?string $throttle): static
    {
        $this->throttle = is_string($throttle) && trim($throttle) !== '' ? trim($throttle) : null;

        return $this;
    }

    public function dailyLimit(?int $maxPerActor): static
    {
        $this->dailyLimit = $maxPerActor !== null && $maxPerActor > 0 ? $maxPerActor : null;

        return $this;
    }

    public function maxPromptLength(int $chars): static
    {
        $this->maxPromptLength = max(20, min(2000, $chars));

        return $this;
    }

    public function maxOutputTokens(int $tokens): static
    {
        $this->maxOutputTokens = max(128, min(4096, $tokens));

        return $this;
    }

    public function cacheTtlSeconds(int $seconds): static
    {
        $this->cacheTtlSeconds = max(0, $seconds);
        $this->explicitCacheTtlSeconds = true;

        return $this;
    }

    public function summaryCacheTtlSeconds(int $seconds): static
    {
        $this->summaryCacheTtlSeconds = max(0, $seconds);
        $this->explicitSummaryCacheTtlSeconds = true;

        return $this;
    }

    public function cacheStore(?string $store): static
    {
        $this->cacheStore = is_string($store) && trim($store) !== '' ? trim($store) : null;

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function excludeColumns(array $keys): static
    {
        $this->excludedColumns = array_values(array_unique(array_filter(
            array_map('strval', $keys),
            static fn (string $k): bool => $k !== '',
        )));

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function excludeFilters(array $keys): static
    {
        $this->excludedFilters = array_values(array_unique(array_filter(
            array_map('strval', $keys),
            static fn (string $k): bool => $k !== '',
        )));

        return $this;
    }

    public function maxEnumOptions(int $max): static
    {
        $this->maxEnumOptions = max(5, min(200, $max));

        return $this;
    }

    public function allowRowSample(bool $enabled = true, int $maxRows = 5): static
    {
        $this->allowRowSample = $enabled;
        $this->maxSampleRows = max(1, min(20, $maxRows));

        return $this;
    }

    /**
     * @param  Closure(array<string, mixed>, Request): array<string, mixed>  $callback
     */
    public function redactSampleRow(Closure $callback): static
    {
        $this->redactSampleRow = $callback;

        return $this;
    }

    public function allowImportSampleValues(bool $enabled = true, int $maxValuesPerHeader = 3): static
    {
        $this->allowImportSampleValues = $enabled;
        $this->maxImportSampleValues = max(1, min(5, $maxValuesPerHeader));

        return $this;
    }

    public function mergeMode(string $mode = 'merge'): static
    {
        $normalized = strtolower(trim($mode));

        if (! in_array($normalized, ['merge', 'replace'], true)) {
            throw new InvalidArgumentException("Invalid AI mergeMode [{$mode}]. Expected 'merge' or 'replace'.");
        }

        $this->mergeMode = $normalized;

        return $this;
    }

    /**
     * @param  list<string>  $prompts
     */
    public function examplePrompts(array $prompts): static
    {
        $sanitized = [];

        foreach ($prompts as $prompt) {
            if (! is_scalar($prompt)) {
                continue;
            }

            $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $prompt));

            if ($clean === '') {
                continue;
            }

            $sanitized[] = mb_substr($clean, 0, 120);

            if (count($sanitized) >= 6) {
                break;
            }
        }

        $this->examplePrompts = $sanitized;

        return $this;
    }

    public function systemContext(?string $context): static
    {
        if ($context === null) {
            $this->systemContext = null;

            return $this;
        }

        $clean = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $context));
        $this->systemContext = $clean !== '' ? mb_substr($clean, 0, 1000) : null;

        return $this;
    }

    public function getDriver(): ?string
    {
        return $this->driver;
    }

    public function allowsQuery(): bool
    {
        return $this->query;
    }

    public function allowsSummarize(): bool
    {
        return $this->summarize;
    }

    public function allowsImportAssist(): bool
    {
        return $this->importAssist;
    }

    public function allowsRowDrillDown(): bool
    {
        return $this->rowDrillDown;
    }

    /**
     * @return 'auto'|'enabled'|'disabled'
     */
    public function getRowDrillDownLinkBusMode(): string
    {
        return $this->rowDrillDownLinkBusMode;
    }

    /**
     * @return array<string, string>
     */
    public function getRowDrillDownLinkedTables(): array
    {
        return $this->rowDrillDownLinkedTables;
    }

    /**
     * @return array<string, string>
     */
    public function getRowDrillDownDetailTabs(): array
    {
        return $this->rowDrillDownDetailTabs;
    }

    /**
     * @return array<string, string>
     */
    public function getRowDrillDownSubTables(): array
    {
        return $this->rowDrillDownSubTables;
    }

    /**
     * @return list<string>|null
     */
    public function getRowDrillDownSummaryColumns(): ?array
    {
        return $this->rowDrillDownSummaryColumns;
    }

    public function getRowDrillDownCandidateLimit(): int
    {
        return $this->rowDrillDownCandidateLimit;
    }

    public function isCapabilityEnabled(string $capability): bool
    {
        return match ($capability) {
            'query' => $this->query,
            'summarize' => $this->summarize,
            'import_assist' => $this->importAssist,
            'row_drill_down' => $this->rowDrillDown,
            default => false,
        };
    }

    public function hasExplicitAuthorize(): bool
    {
        return $this->explicitAuthorize;
    }

    public function isAuthorized(Request $request): bool
    {
        return $this->evaluateAuthCallback($this->authorize, $request);
    }

    public function hasCapabilityAuthorize(string $capability): bool
    {
        return $this->resolveCapabilityAuth($capability) !== null;
    }

    public function isCapabilityAuthorized(string $capability, Request $request): ?bool
    {
        $callback = $this->resolveCapabilityAuth($capability);

        if ($callback === null) {
            return null;
        }

        return $this->evaluateAuthCallback($callback, $request);
    }

    public function getThrottle(): ?string
    {
        return $this->throttle;
    }

    public function getDailyLimit(): ?int
    {
        return $this->dailyLimit;
    }

    public function getMaxPromptLength(): int
    {
        return $this->maxPromptLength;
    }

    public function getMaxOutputTokens(): int
    {
        return $this->maxOutputTokens;
    }

    public function getCacheTtlSeconds(): int
    {
        return $this->cacheTtlSeconds;
    }

    public function getSummaryCacheTtlSeconds(): int
    {
        if ($this->explicitSummaryCacheTtlSeconds) {
            return $this->summaryCacheTtlSeconds;
        }

        if ($this->explicitCacheTtlSeconds) {
            return $this->cacheTtlSeconds === 0 ? 0 : $this->cacheTtlSeconds;
        }

        return $this->summaryCacheTtlSeconds;
    }

    public function getCacheStore(): ?string
    {
        return $this->cacheStore;
    }

    /**
     * @return list<string>
     */
    public function getExcludedColumns(): array
    {
        return $this->excludedColumns;
    }

    /**
     * @return list<string>
     */
    public function getExcludedFilters(): array
    {
        return $this->excludedFilters;
    }

    public function getMaxEnumOptions(): int
    {
        return $this->maxEnumOptions;
    }

    public function allowsRowSample(): bool
    {
        return $this->allowRowSample;
    }

    public function getMaxSampleRows(): int
    {
        return $this->maxSampleRows;
    }

    public function getRedactSampleRow(): ?Closure
    {
        return $this->redactSampleRow;
    }

    public function allowsImportSampleValues(): bool
    {
        return $this->allowImportSampleValues;
    }

    public function getMaxImportSampleValues(): int
    {
        return $this->maxImportSampleValues;
    }

    public function getMergeMode(): string
    {
        return $this->mergeMode;
    }

    /**
     * @return list<string>
     */
    public function getExamplePrompts(): array
    {
        return $this->examplePrompts;
    }

    public function getSystemContext(): ?string
    {
        return $this->systemContext;
    }

    private function resolveCapabilityAuth(string $capability): bool|Closure|null
    {
        return match ($capability) {
            'query' => $this->authorizeQuery,
            'summarize' => $this->authorizeSummarize,
            'import_assist' => $this->authorizeImportAssist,
            'row_drill_down' => $this->authorizeRowDrillDown,
            default => null,
        };
    }

    /**
     * @param  array<int|string, mixed>  $entries
     * @return array<string, string>
     */
    private function normalizeLabeledKeyMap(array $entries, string $keyPattern, int $maxEntries = 12, int $maxLabelLength = 80): array
    {
        $normalized = [];

        foreach ($entries as $rawKey => $rawValue) {
            if (is_int($rawKey)) {
                if (! is_string($rawValue)) {
                    continue;
                }

                $key = trim($rawValue);
                $rawLabel = '';
            } else {
                $key = trim((string) $rawKey);
                $rawLabel = is_scalar($rawValue) ? (string) $rawValue : '';
            }

            if ($key === '' || preg_match($keyPattern, $key) !== 1) {
                continue;
            }

            $stripped = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $rawLabel);

            if ($stripped === null) {
                $stripped = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawLabel);
            }

            $cleanLabel = trim((string) $stripped);

            if ($cleanLabel === '') {
                $cleanLabel = Str::headline($key);
            }

            $normalized[$key] = mb_substr($cleanLabel, 0, $maxLabelLength);

            if (count($normalized) >= $maxEntries) {
                break;
            }
        }

        return $normalized;
    }

    private function evaluateAuthCallback(bool|Closure $callback, Request $request): bool
    {
        if (is_bool($callback)) {
            return $callback;
        }

        $reflection = new ReflectionFunction($callback);
        $params = $reflection->getParameters();

        if ($params === []) {
            return (bool) $callback();
        }

        $firstType = $params[0]->getType();

        if (count($params) >= 2) {
            if ($firstType instanceof ReflectionNamedType && ($firstType->getName() === Request::class || is_a($request, $firstType->getName()))) {
                return (bool) $callback($request, $request->user());
            }

            return (bool) $callback($request->user(), $request);
        }

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() !== Request::class && ! is_a($request, $firstType->getName())) {
            return (bool) $callback($request->user(), $request);
        }

        if ($firstType === null && $params[0]->getName() === 'user') {
            return (bool) $callback($request->user());
        }

        return (bool) $callback($request);
    }
}
