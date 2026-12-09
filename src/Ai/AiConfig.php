<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Ai\Prompts\AiPromptTemplate;
use Tabula\Contracts\AiPromptLibraryStore;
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

    protected bool $voiceInput = false;

    protected bool $voiceAutoSubmitToPreview = false;

    protected int $voiceMaxDurationSeconds = 30;

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected bool|Closure|null $authorizeQuery = null;

    protected bool|Closure|null $authorizeSummarize = null;

    protected bool|Closure|null $authorizeImportAssist = null;

    protected ?string $throttle = null;

    protected ?int $dailyLimit = null;

    /** @var AiTokenBudgetConfig|Closure(Request): (AiTokenBudgetConfig|bool|null)|bool|null */
    protected AiTokenBudgetConfig|Closure|bool|null $tokenBudget = null;

    /** @var Closure(Request): (string|int|null)|string|null */
    protected Closure|string|null $tenantResolver = null;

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

    protected bool $copyableBrief = false;

    protected bool $copyableBriefDefaultIncludeSnapshot = false;

    protected bool $auditBriefCopies = false;

    protected ?string $briefTitle = null;

    protected ?bool $promptLibrary = null;

    /** @var list<AiPromptTemplate> */
    protected array $promptTemplates = [];

    protected AiPromptLibraryStore|string|null $promptLibraryStore = null;

    protected ?bool $allowSavedPrompts = null;

    protected bool $allowSharedPrompts = false;

    protected bool|Closure|null $manageSharedPrompts = null;

    protected int $maxSavedPrompts = 25;

    protected bool|Closure|null $authorizePromptLibrary = null;

    protected bool|Closure|null $authorizeManagePrompts = null;

    protected bool|Closure|null $authorizeSharePrompts = null;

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

            $voiceMaxDuration = $repo->get('tabula.ai.voice_max_duration_seconds', 30);
            if (is_numeric($voiceMaxDuration)) {
                $this->voiceMaxDurationSeconds = max(5, min(60, (int) $voiceMaxDuration));
            }

            $maxSaved = $repo->get('tabula.ai.prompt_library.max_prompts_per_user_per_table', 25);
            if (is_numeric($maxSaved)) {
                $this->maxSavedPrompts = max(1, min(100, (int) $maxSaved));
            }

            $allowShared = $repo->get('tabula.ai.prompt_library.allow_shared_prompts', false);
            if (is_bool($allowShared)) {
                $this->allowSharedPrompts = $allowShared;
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

    public function copyableBrief(
        bool $enabled = true,
        bool $defaultIncludeSnapshot = false,
        bool $auditCopies = false,
    ): static {
        $this->copyableBrief = $enabled;
        $this->copyableBriefDefaultIncludeSnapshot = $enabled && $defaultIncludeSnapshot;
        $this->auditBriefCopies = $enabled && $auditCopies;

        return $this;
    }

    public function briefTitle(?string $title): static
    {
        if ($title === null) {
            $this->briefTitle = null;

            return $this;
        }

        $withoutBidi = preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', $title) ?? $title;
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $withoutBidi);

        if ($cleaned === null) {
            $cleaned = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $withoutBidi);
        }

        $clean = trim($cleaned);
        $this->briefTitle = $clean !== '' ? mb_substr($clean, 0, 120) : null;

        return $this;
    }

    public function voiceInput(
        bool $enabled = true,
        ?bool $autoSubmitToPreview = null,
        ?int $maxDurationSeconds = null,
    ): static {
        $this->voiceInput = $enabled;

        if ($autoSubmitToPreview !== null) {
            $this->voiceAutoSubmitToPreview = $autoSubmitToPreview;
        }

        if ($maxDurationSeconds !== null) {
            $this->voiceMaxDurationSeconds = max(5, min(60, $maxDurationSeconds));
        }

        return $this;
    }

    public function voiceAutoSubmitToPreview(bool $enabled = true): static
    {
        $this->voiceAutoSubmitToPreview = $enabled;

        return $this;
    }

    public function voiceMaxDurationSeconds(int $seconds): static
    {
        $this->voiceMaxDurationSeconds = max(5, min(60, $seconds));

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

    /**
     * @param  AiTokenBudgetConfig|Closure(Request): (AiTokenBudgetConfig|bool|null)|bool|null  $budget
     */
    public function tokenBudget(AiTokenBudgetConfig|Closure|bool|null $budget = true): static
    {
        $this->tokenBudget = $budget;

        return $this;
    }

    /**
     * @param  Closure(Request): (string|int|null)|string|null  $resolver
     */
    public function tenantResolver(Closure|string|null $resolver): static
    {
        $this->tenantResolver = is_string($resolver)
            ? (trim($resolver) !== '' ? trim($resolver) : null)
            : $resolver;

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

    public function promptLibrary(bool $enabled = true): static
    {
        $this->promptLibrary = $enabled;

        return $this;
    }

    /**
     * @param  list<AiPromptTemplate>  $templates
     */
    public function prompts(array $templates): static
    {
        $validated = [];

        foreach ($templates as $template) {
            if (! $template instanceof AiPromptTemplate) {
                throw new InvalidArgumentException('All AI prompt templates must be instances of '.AiPromptTemplate::class.'.');
            }

            $validated[] = $template;
        }

        $this->promptTemplates = $validated;

        return $this;
    }

    public function promptLibraryStore(AiPromptLibraryStore|string|null $store): static
    {
        if (is_string($store)) {
            $trimmed = trim($store);
            $this->promptLibraryStore = $trimmed !== '' ? $trimmed : null;
        } else {
            $this->promptLibraryStore = $store;
        }

        return $this;
    }

    public function allowSavedPrompts(bool $enabled = true): static
    {
        $this->allowSavedPrompts = $enabled;

        return $this;
    }

    public function allowSharedPrompts(bool $enabled = true): static
    {
        $this->allowSharedPrompts = $enabled;

        return $this;
    }

    public function manageSharedPrompts(bool|Closure $callback): static
    {
        $this->manageSharedPrompts = $callback;

        return $this;
    }

    public function maxSavedPrompts(int $max): static
    {
        $this->maxSavedPrompts = max(1, min(100, $max));

        return $this;
    }

    public function authorizePromptLibrary(bool|Closure $callback): static
    {
        $this->authorizePromptLibrary = $callback;

        return $this;
    }

    public function authorizeManagePrompts(bool|Closure $callback): static
    {
        $this->authorizeManagePrompts = $callback;

        return $this;
    }

    public function authorizeSharePrompts(bool|Closure $callback): static
    {
        $this->authorizeSharePrompts = $callback;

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

    public function allowsCopyableBrief(): bool
    {
        return $this->copyableBrief;
    }

    public function copyableBriefDefaultIncludeSnapshot(): bool
    {
        return $this->copyableBrief && $this->copyableBriefDefaultIncludeSnapshot;
    }

    public function shouldAuditBriefCopies(): bool
    {
        return $this->copyableBrief && $this->auditBriefCopies;
    }

    public function getBriefTitle(): ?string
    {
        return $this->briefTitle;
    }

    public function allowsVoiceInput(): bool
    {
        return $this->voiceInput;
    }

    public function allowsVoiceAutoSubmitToPreview(): bool
    {
        return $this->voiceInput && $this->voiceAutoSubmitToPreview;
    }

    public function getVoiceMaxDurationSeconds(): int
    {
        return $this->voiceMaxDurationSeconds;
    }

    public function isCapabilityEnabled(string $capability): bool
    {
        return match ($capability) {
            'query' => $this->query,
            'summarize' => $this->summarize,
            'import_assist' => $this->importAssist,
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

    /**
     * @return AiTokenBudgetConfig|Closure(Request): (AiTokenBudgetConfig|bool|null)|bool|null
     */
    public function getTokenBudget(): AiTokenBudgetConfig|Closure|bool|null
    {
        return $this->tokenBudget;
    }

    /**
     * @return Closure(Request): (string|int|null)|string|null
     */
    public function getTenantResolver(): Closure|string|null
    {
        return $this->tenantResolver;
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

    public function allowsPromptLibrary(): bool
    {
        if ($this->promptLibrary !== null) {
            return $this->promptLibrary;
        }

        return $this->promptTemplates !== [] || $this->promptLibraryStore !== null;
    }

    public function allowsSavedPrompts(): bool
    {
        if (! $this->allowsPromptLibrary()) {
            return false;
        }

        if ($this->allowSavedPrompts !== null) {
            return $this->allowSavedPrompts;
        }

        return $this->promptLibrary === true || $this->promptLibraryStore !== null;
    }

    public function allowsSharedPrompts(): bool
    {
        return $this->allowSharedPrompts;
    }

    public function canManageSharedPrompts(Request $request): bool
    {
        if ($this->manageSharedPrompts === null) {
            return false;
        }

        return $this->evaluateAuthCallback($this->manageSharedPrompts, $request);
    }

    public function getMaxSavedPrompts(): int
    {
        return $this->maxSavedPrompts;
    }

    /**
     * @return list<AiPromptTemplate>
     */
    public function getPromptTemplates(): array
    {
        return $this->promptTemplates;
    }

    public function getPromptLibraryStore(): AiPromptLibraryStore|string|null
    {
        return $this->promptLibraryStore;
    }

    public function isPromptLibraryAbilityAuthorized(string $ability, Request $request): ?bool
    {
        $callback = match ($ability) {
            'list' => $this->authorizePromptLibrary,
            'create', 'update', 'delete' => $this->authorizeManagePrompts,
            'share' => $this->authorizeSharePrompts,
            default => null,
        };

        if ($callback === null) {
            return null;
        }

        return $this->evaluateAuthCallback($callback, $request);
    }

    private function resolveCapabilityAuth(string $capability): bool|Closure|null
    {
        return match ($capability) {
            'query' => $this->authorizeQuery,
            'summarize' => $this->authorizeSummarize,
            'import_assist' => $this->authorizeImportAssist,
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
