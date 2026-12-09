<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Support\ContainerConfig;

/**
 * Fluent per-table configuration for opt-in schema-constrained AI capabilities, guardrails, privacy, and caching.
 */
class AiConfig
{
    protected ?string $driver = null;

    protected bool $query = true;

    protected bool $summarize = false;

    protected bool $importAssist = false;

    protected bool $savedViews = false;

    protected bool $quickCreate = false;

    protected bool $exportPrefill = false;

    protected bool $schedulePrefill = false;

    protected bool $alertPrefill = false;

    protected bool $viewNavigation = false;

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected bool|Closure|null $authorizeQuery = null;

    protected bool|Closure|null $authorizeSummarize = null;

    protected bool|Closure|null $authorizeImportAssist = null;

    protected bool|Closure|null $authorizeSavedViews = null;

    protected bool|Closure|null $authorizeQuickCreate = null;

    protected bool|Closure|null $authorizeExportPrefill = null;

    protected bool|Closure|null $authorizeSchedulePrefill = null;

    protected bool|Closure|null $authorizeAlertPrefill = null;

    protected ?string $throttle = null;

    protected ?int $dailyLimit = null;

    protected int $maxPromptLength = 500;

    protected int $maxQuickCreateSnippetLength = 2000;

    protected int $maxOutputTokens = 1024;

    protected int $cacheTtlSeconds = 300;

    protected bool $explicitCacheTtlSeconds = false;

    protected int $summaryCacheTtlSeconds = 120;

    protected bool $explicitSummaryCacheTtlSeconds = false;

    protected int $savedViewCacheTtlSeconds = 0;

    protected int $quickCreateCacheTtlSeconds = 0;

    protected ?string $cacheStore = null;

    /** @var list<string> */
    protected array $excludedColumns = [];

    /** @var list<string> */
    protected array $excludedFilters = [];

    /** @var list<string> */
    protected array $excludedQuickCreateFields = [];

    protected int $maxEnumOptions = 50;

    protected bool $allowRowSample = false;

    protected int $maxSampleRows = 5;

    protected ?Closure $redactSampleRow = null;

    protected bool $allowImportSampleValues = false;

    protected int $maxImportSampleValues = 3;

    protected string $mergeMode = 'merge';

    /** @var list<string> */
    protected array $examplePrompts = [];

    /** @var list<string> */
    protected array $quickCreateExampleSnippets = [];

    protected ?string $systemContext = null;

    final protected function __construct()
    {
        $repo = ContainerConfig::config();

        if ($repo !== null) {
            $maxPrompt = $repo->get('tabula.ai.max_prompt_length', 500);
            if (is_numeric($maxPrompt)) {
                $this->maxPromptLength = max(20, min(2000, (int) $maxPrompt));
            }

            $maxSnippet = $repo->get('tabula.ai.max_quick_create_snippet_length', 2000);
            if (is_numeric($maxSnippet)) {
                $this->maxQuickCreateSnippetLength = max(50, min(8000, (int) $maxSnippet));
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

            $quickCreateTtl = $repo->get('tabula.ai.quick_create_cache_ttl_seconds', 0);
            if (is_numeric($quickCreateTtl)) {
                $this->quickCreateCacheTtlSeconds = max(0, (int) $quickCreateTtl);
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

    public function savedViews(bool $enabled = true): static
    {
        $this->savedViews = $enabled;

        return $this;
    }

    public function quickCreate(bool $enabled = true): static
    {
        $this->quickCreate = $enabled;

        return $this;
    }

    public function exportPrefill(bool $enabled = true): static
    {
        $this->exportPrefill = $enabled;

        return $this;
    }

    public function schedulePrefill(bool $enabled = true): static
    {
        $this->schedulePrefill = $enabled;

        return $this;
    }

    public function alertPrefill(bool $enabled = true): static
    {
        $this->alertPrefill = $enabled;

        return $this;
    }

    public function viewNavigation(bool $enabled = true): static
    {
        $this->viewNavigation = $enabled;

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

    public function authorizeSavedViews(bool|Closure $callback): static
    {
        $this->authorizeSavedViews = $callback;

        return $this;
    }

    public function authorizeQuickCreate(bool|Closure $callback): static
    {
        $this->authorizeQuickCreate = $callback;

        return $this;
    }

    public function authorizeExportPrefill(bool|Closure $callback): static
    {
        $this->authorizeExportPrefill = $callback;

        return $this;
    }

    public function authorizeSchedulePrefill(bool|Closure $callback): static
    {
        $this->authorizeSchedulePrefill = $callback;

        return $this;
    }

    public function authorizeAlertPrefill(bool|Closure $callback): static
    {
        $this->authorizeAlertPrefill = $callback;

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

    public function maxQuickCreateSnippetLength(int $chars): static
    {
        $this->maxQuickCreateSnippetLength = max(50, min(8000, $chars));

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

    public function savedViewCacheTtlSeconds(int $seconds): static
    {
        $this->savedViewCacheTtlSeconds = max(0, $seconds);

        return $this;
    }

    public function quickCreateCacheTtlSeconds(int $seconds): static
    {
        $this->quickCreateCacheTtlSeconds = max(0, $seconds);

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

    /**
     * @param  list<string>  $names
     */
    public function excludeQuickCreateFields(array $names): static
    {
        $this->excludedQuickCreateFields = array_values(array_unique(array_filter(
            array_map('strval', $names),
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

    /**
     * @param  list<string>  $snippets
     */
    public function quickCreateExampleSnippets(array $snippets): static
    {
        $sanitized = [];

        foreach ($snippets as $snippet) {
            if (! is_scalar($snippet)) {
                continue;
            }

            $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $snippet));

            if ($clean === '') {
                continue;
            }

            $sanitized[] = mb_substr($clean, 0, 240);

            if (count($sanitized) >= 4) {
                break;
            }
        }

        $this->quickCreateExampleSnippets = $sanitized;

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

    public function allowsSavedViews(): bool
    {
        return $this->savedViews;
    }

    public function allowsQuickCreate(): bool
    {
        return $this->quickCreate;
    }

    public function allowsExportPrefill(): bool
    {
        return $this->exportPrefill;
    }

    public function allowsSchedulePrefill(): bool
    {
        return $this->schedulePrefill;
    }

    public function allowsAlertPrefill(): bool
    {
        return $this->alertPrefill;
    }

    public function allowsAnyPrefill(): bool
    {
        return $this->exportPrefill || $this->schedulePrefill || $this->alertPrefill;
    }

    public function allowsViewNavigation(): bool
    {
        return $this->viewNavigation;
    }

    public function isCapabilityEnabled(string $capability): bool
    {
        return match ($capability) {
            'query' => $this->query,
            'summarize' => $this->summarize,
            'import_assist' => $this->importAssist,
            'saved_views' => $this->savedViews,
            'quick_create' => $this->quickCreate,
            'export_prefill' => $this->exportPrefill,
            'schedule_prefill' => $this->schedulePrefill,
            'alert_prefill' => $this->alertPrefill,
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

    public function getMaxQuickCreateSnippetLength(): int
    {
        return $this->maxQuickCreateSnippetLength;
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

    public function getSavedViewCacheTtlSeconds(): int
    {
        return $this->savedViewCacheTtlSeconds;
    }

    public function getQuickCreateCacheTtlSeconds(): int
    {
        return $this->quickCreateCacheTtlSeconds;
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

    /**
     * @return list<string>
     */
    public function getExcludedQuickCreateFields(): array
    {
        return $this->excludedQuickCreateFields;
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

    /**
     * @return list<string>
     */
    public function getQuickCreateExampleSnippets(): array
    {
        return $this->quickCreateExampleSnippets;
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
            'saved_views' => $this->authorizeSavedViews,
            'quick_create' => $this->authorizeQuickCreate,
            'export_prefill' => $this->authorizeExportPrefill,
            'schedule_prefill' => $this->authorizeSchedulePrefill,
            'alert_prefill' => $this->authorizeAlertPrefill,
            default => null,
        };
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
