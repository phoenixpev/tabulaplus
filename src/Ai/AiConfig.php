<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Closure;
use Illuminate\Http\Request;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Support\Bcp47Locale;
use Tabula\Support\ContainerConfig;

/**
 * Fluent per-table configuration for opt-in schema-constrained AI capabilities, guardrails, privacy, and caching.
 */
class AiConfig
{
    public const int HARD_MAX_PIN_ROWS = 25;

    public const int HARD_MAX_COMPARE_ROWS = 6;

    public const int DEFAULT_MAX_TURNS = 5;

    public const int MAX_ALLOWED_TURNS = 10;

    protected ?string $driver = null;

    protected bool $query = true;

    protected bool $summarize = false;

    protected bool $importAssist = false;

    protected bool $columnVisibility = false;

    protected bool $columnLayout = false;

    protected bool $pinRows = false;

    protected int $maxPinRows = 10;

    protected bool $compareRows = false;

    protected bool $allowActions = false;

    protected bool $allowBulkActions = false;

    protected bool $batchEdits = false;

    protected ?int $maxBatchEditChanges = null;

    protected bool $requireBatchEditTarget = false;

    protected bool $conditionalFormatting = false;

    protected bool $formulaColumns = false;

    protected bool $savedViews = false;

    protected bool $quickCreate = false;

    protected bool $exportPrefill = false;

    protected bool $schedulePrefill = false;

    protected bool $alertPrefill = false;

    protected bool $viewNavigation = false;

    protected bool $multiTurn = false;

    protected int $maxTurns = self::DEFAULT_MAX_TURNS;

    protected bool $outlierInvestigation = false;

    protected bool $whatIfSimulation = false;

    protected bool|Closure $authorize = true;

    protected bool $explicitAuthorize = false;

    protected bool|Closure|null $authorizeQuery = null;

    protected bool|Closure|null $authorizeSummarize = null;

    protected bool|Closure|null $authorizeImportAssist = null;

    protected bool|Closure|null $authorizePinRows = null;

    protected bool|Closure|null $authorizeCompareRows = null;

    /** @var list<string>|null */
    protected ?array $pinRowSummaryColumns = null;

    /** @var list<string>|null */
    protected ?array $compareRowSummaryColumns = null;

    protected bool|Closure|null $authorizeActions = null;

    protected bool|Closure|null $authorizeBulkActions = null;

    protected int $maxActionAffectedRows = 2000;

    protected int $hardMaxActionAffectedRows = 10000;

    /** @var list<string>|null */
    protected ?array $actionPreviewColumns = null;

    protected int $actionTokenTtlSeconds = 300;

    protected bool $requireTypedConfirmForDanger = true;

    protected bool|Closure|null $authorizeBatchEdits = null;

    protected bool|Closure|null $authorizeConditionalFormatting = null;

    protected bool|Closure|null $authorizeFormulaColumns = null;

    protected bool|Closure|null $authorizeSavedViews = null;

    protected bool|Closure|null $authorizeQuickCreate = null;

    protected bool|Closure|null $authorizeExportPrefill = null;

    protected bool|Closure|null $authorizeSchedulePrefill = null;

    protected bool|Closure|null $authorizeAlertPrefill = null;

    protected bool|Closure|null $authorizeOutlierInvestigation = null;

    protected bool|Closure|null $authorizeWhatIfSimulation = null;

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

    protected int $outlierCacheTtlSeconds = 120;

    protected bool $explicitOutlierCacheTtlSeconds = false;

    protected int $outlierMaxProfiledColumns = 12;

    protected int $outlierMaxCards = 3;

    protected int $outlierRowScanCap = 10000;

    protected float $outlierSigmaThreshold = 2.5;

    protected ?int $outlierMaxExecutionMs = null;

    protected int $whatIfSimulationCacheTtlSeconds = 120;

    protected bool $explicitWhatIfSimulationCacheTtlSeconds = false;

    protected int $whatIfSimulationMaxRows = 25_000;

    protected int $whatIfSimulationMaxGroups = 25;

    protected ?string $cacheStore = null;

    /** @var list<string> */
    protected array $excludedColumns = [];

    /** @var list<string> */
    protected array $excludedEditableColumns = [];

    /** @var list<string> */
    protected array $whatIfSimulationExcludedColumns = [];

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

    protected string $formattingMergeMode = 'merge';

    /** @var list<string> */
    protected array $examplePrompts = [];

    /** @var list<string> */
    protected array $batchEditExamplePrompts = [];

    /** @var list<string> */
    protected array $formattingExamplePrompts = [];

    protected int $maxFormulaPreviewRows = 5;

    /** @var list<string> */
    protected array $formulaExamplePrompts = [];

    /** @var list<string> */
    protected array $quickCreateExampleSnippets = [];

    /** @var list<string> */
    protected array $whatIfSimulationExamplePrompts = [];

    protected ?string $systemContext = null;

    protected bool $multiLanguage = false;

    protected string $responseLocaleMode = 'table_locale';

    /** @var list<string> */
    protected array $allowedResponseLocales = [];

    /** @var array<string, array<string, list<string>>> */
    protected array $enumSynonyms = [];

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

            $maxPinRows = $repo->get('tabula.ai.max_pin_rows', 10);
            if (is_numeric($maxPinRows)) {
                $this->maxPinRows = max(1, min(self::HARD_MAX_PIN_ROWS, (int) $maxPinRows));
            }

            $batchEditMax = $repo->get('tabula.ai.batch_edit_max_changes');
            if (is_numeric($batchEditMax) && (int) $batchEditMax >= 1) {
                $this->maxBatchEditChanges = (int) $batchEditMax;
            }

            $defaultMaxTurns = $repo->get('tabula.ai.multi_turn_max_turns', self::DEFAULT_MAX_TURNS);
            if (is_numeric($defaultMaxTurns)) {
                $this->maxTurns = max(1, min(self::MAX_ALLOWED_TURNS, (int) $defaultMaxTurns));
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

            $outlierTtl = $repo->get('tabula.ai.outlier_cache_ttl_seconds', 120);
            if (is_numeric($outlierTtl)) {
                $this->outlierCacheTtlSeconds = max(0, (int) $outlierTtl);
            }

            $outlierMaxMs = $repo->get('tabula.ai.outlier_max_execution_ms', 3000);
            if (is_numeric($outlierMaxMs) && (int) $outlierMaxMs > 0) {
                $this->outlierMaxExecutionMs = max(250, min(15000, (int) $outlierMaxMs));
            }

            $whatIfTtl = $repo->get('tabula.ai.what_if_cache_ttl_seconds', 120);
            if (is_numeric($whatIfTtl)) {
                $this->whatIfSimulationCacheTtlSeconds = max(0, (int) $whatIfTtl);
            }

            $whatIfMaxRows = $repo->get('tabula.ai.what_if_max_rows', 25_000);
            if (is_numeric($whatIfMaxRows)) {
                $this->whatIfSimulationMaxRows = max(100, min(100_000, (int) $whatIfMaxRows));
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

            $hardMaxAffected = $repo->get('tabula.ai.actions.hard_max_affected_rows', 10000);
            if (is_numeric($hardMaxAffected)) {
                $this->hardMaxActionAffectedRows = max(1, (int) $hardMaxAffected);
            }

            $maxAffected = $repo->get('tabula.ai.actions.max_affected_rows', 2000);
            if (is_numeric($maxAffected)) {
                $this->maxActionAffectedRows = max(1, min($this->hardMaxActionAffectedRows, (int) $maxAffected));
            }

            $actionTtl = $repo->get('tabula.ai.actions.ttl_seconds', 300);
            if (is_numeric($actionTtl)) {
                $this->actionTokenTtlSeconds = max(30, min(1800, (int) $actionTtl));
            }

            $requireTypedDanger = $repo->get('tabula.ai.actions.require_typed_confirm_for_danger', true);
            $this->requireTypedConfirmForDanger = (bool) $requireTypedDanger;

            $formulaPreviewRows = $repo->get('tabula.ai.formula_preview_rows', 5);
            if (is_numeric($formulaPreviewRows)) {
                $this->maxFormulaPreviewRows = max(1, min(10, (int) $formulaPreviewRows));
            }

            $multiLang = $repo->get('tabula.ai.multi_language', false);
            $this->multiLanguage = is_bool($multiLang)
                ? $multiLang
                : (filter_var($multiLang, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false);

            $mode = $repo->get('tabula.ai.response_locale_mode', 'table_locale');
            if (is_string($mode)) {
                $normalizedMode = strtolower(trim($mode));
                if (in_array($normalizedMode, ['table_locale', 'match_prompt'], true)) {
                    $this->responseLocaleMode = $normalizedMode;
                }
            }

            $allowedLocales = $repo->get('tabula.ai.allowed_response_locales', []);
            if (is_array($allowedLocales)) {
                $this->allowedResponseLocales = Bcp47Locale::normalizeList($allowedLocales);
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

    public function columnVisibility(bool $enabled = true): static
    {
        $this->columnVisibility = $enabled;

        return $this;
    }

    public function savedViews(bool $enabled = true): static
    {
        $this->savedViews = $enabled;

        return $this;
    }

    public function columnLayout(bool $enabled = true): static
    {
        $this->columnLayout = $enabled;

        return $this;
    }

    public function quickCreate(bool $enabled = true): static
    {
        $this->quickCreate = $enabled;

        return $this;
    }

    public function pinRows(bool $enabled = true, int $maxRows = 10): static
    {
        $this->pinRows = $enabled;
        $this->maxPinRows = max(1, min(self::HARD_MAX_PIN_ROWS, $maxRows));

        return $this;
    }

    public function exportPrefill(bool $enabled = true): static
    {
        $this->exportPrefill = $enabled;

        return $this;
    }

    public function compareRows(bool $enabled = true): static
    {
        $this->compareRows = $enabled;

        return $this;
    }

    public function schedulePrefill(bool $enabled = true): static
    {
        $this->schedulePrefill = $enabled;

        return $this;
    }

    public function actions(bool $enabled = true): static
    {
        $this->allowActions = $enabled;

        return $this;
    }

    public function alertPrefill(bool $enabled = true): static
    {
        $this->alertPrefill = $enabled;

        return $this;
    }

    public function bulkActions(bool $enabled = true): static
    {
        $this->allowBulkActions = $enabled;

        return $this;
    }

    public function viewNavigation(bool $enabled = true): static
    {
        $this->viewNavigation = $enabled;

        return $this;
    }

    public function batchEdits(bool $enabled = true, ?int $maxChanges = null, bool $requireTarget = false): static
    {
        $this->batchEdits = $enabled;

        if ($maxChanges !== null) {
            $this->maxBatchEditChanges = max(1, $maxChanges);
        }

        $this->requireBatchEditTarget = $requireTarget;

        return $this;
    }

    public function conditionalFormatting(bool $enabled = true): static
    {
        $this->conditionalFormatting = $enabled;

        return $this;
    }

    public function multiTurn(bool $enabled = true, ?int $maxTurns = null): static
    {
        $this->multiTurn = $enabled;

        if ($maxTurns !== null) {
            $this->maxTurns = max(1, min(self::MAX_ALLOWED_TURNS, $maxTurns));
        }

        return $this;
    }

    public function outlierInvestigation(bool $enabled = true): static
    {
        $this->outlierInvestigation = $enabled;

        return $this;
    }

    public function formulaColumns(bool $enabled = true): static
    {
        $this->formulaColumns = $enabled;

        return $this;
    }

    public function whatIfSimulation(bool $enabled = true): static
    {
        $this->whatIfSimulation = $enabled;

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

    public function authorizePinRows(bool|Closure $callback): static
    {
        $this->authorizePinRows = $callback;

        return $this;
    }

    public function authorizeSavedViews(bool|Closure $callback): static
    {
        $this->authorizeSavedViews = $callback;

        return $this;
    }

    public function authorizeCompareRows(bool|Closure $callback): static
    {
        $this->authorizeCompareRows = $callback;

        return $this;
    }

    public function authorizeQuickCreate(bool|Closure $callback): static
    {
        $this->authorizeQuickCreate = $callback;

        return $this;
    }

    /**
     * @param  list<string>|null  $keys
     */
    public function pinRowSummaryColumns(?array $keys): static
    {
        $this->pinRowSummaryColumns = $this->sanitizeSummaryColumns($keys);

        return $this;
    }

    public function authorizeExportPrefill(bool|Closure $callback): static
    {
        $this->authorizeExportPrefill = $callback;

        return $this;
    }

    /**
     * @param  list<string>|null  $keys
     */
    public function compareRowSummaryColumns(?array $keys): static
    {
        $this->compareRowSummaryColumns = $this->sanitizeSummaryColumns($keys);

        return $this;
    }

    public function authorizeSchedulePrefill(bool|Closure $callback): static
    {
        $this->authorizeSchedulePrefill = $callback;

        return $this;
    }

    public function authorizeActions(bool|Closure $authorize): static
    {
        $this->authorizeActions = $authorize;

        return $this;
    }

    public function authorizeAlertPrefill(bool|Closure $callback): static
    {
        $this->authorizeAlertPrefill = $callback;

        return $this;
    }

    public function authorizeBulkActions(bool|Closure $authorize): static
    {
        $this->authorizeBulkActions = $authorize;

        return $this;
    }

    public function authorizeOutlierInvestigation(bool|Closure $callback): static
    {
        $this->authorizeOutlierInvestigation = $callback;

        return $this;
    }

    public function maxActionAffectedRows(int $max): static
    {
        $this->maxActionAffectedRows = max(1, min($this->hardMaxActionAffectedRows, $max));

        return $this;
    }

    /**
     * @param  list<string>|null  $columns
     */
    public function actionPreviewColumns(?array $columns): static
    {
        if ($columns === null) {
            $this->actionPreviewColumns = null;

            return $this;
        }

        $this->actionPreviewColumns = array_values(array_unique(array_filter(
            array_map('strval', $columns),
            static fn (string $k): bool => $k !== '',
        )));

        return $this;
    }

    public function actionTokenTtlSeconds(int $seconds): static
    {
        $this->actionTokenTtlSeconds = max(30, min(1800, $seconds));

        return $this;
    }

    public function requireTypedConfirmForDanger(bool $required = true): static
    {
        $this->requireTypedConfirmForDanger = $required;

        return $this;
    }

    public function authorizeBatchEdits(bool|Closure $callback): static
    {
        $this->authorizeBatchEdits = $callback;

        return $this;
    }

    public function authorizeConditionalFormatting(bool|Closure $callback): static
    {
        $this->authorizeConditionalFormatting = $callback;

        return $this;
    }

    public function authorizeFormulaColumns(bool|Closure $callback): static
    {
        $this->authorizeFormulaColumns = $callback;

        return $this;
    }

    public function maxFormulaPreviewRows(int $rows): static
    {
        $this->maxFormulaPreviewRows = max(1, min(10, $rows));

        return $this;
    }

    public function authorizeWhatIfSimulation(bool|Closure $callback): static
    {
        $this->authorizeWhatIfSimulation = $callback;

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

    public function outlierCacheTtlSeconds(int $seconds): static
    {
        $this->outlierCacheTtlSeconds = max(0, $seconds);
        $this->explicitOutlierCacheTtlSeconds = true;

        return $this;
    }

    public function outlierMaxProfiledColumns(int $max): static
    {
        $this->outlierMaxProfiledColumns = max(1, min(20, $max));

        return $this;
    }

    public function outlierMaxCards(int $max): static
    {
        $this->outlierMaxCards = max(1, min(5, $max));

        return $this;
    }

    public function outlierRowScanCap(int $rows): static
    {
        $this->outlierRowScanCap = max(100, min(50000, $rows));

        return $this;
    }

    public function outlierSigmaThreshold(float $sigma): static
    {
        $this->outlierSigmaThreshold = max(1.5, min(5.0, $sigma));

        return $this;
    }

    public function outlierMaxExecutionMs(?int $ms): static
    {
        $this->outlierMaxExecutionMs = $ms !== null ? max(250, min(15000, $ms)) : null;

        return $this;
    }

    public function whatIfSimulationCacheTtlSeconds(int $seconds): static
    {
        $this->whatIfSimulationCacheTtlSeconds = max(0, $seconds);
        $this->explicitWhatIfSimulationCacheTtlSeconds = true;

        return $this;
    }

    public function whatIfSimulationMaxRows(int $maxRows): static
    {
        $this->whatIfSimulationMaxRows = max(100, min(100_000, $maxRows));

        return $this;
    }

    public function whatIfSimulationMaxGroups(int $maxGroups): static
    {
        $this->whatIfSimulationMaxGroups = max(5, min(100, $maxGroups));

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
        $this->excludedColumns = $this->sanitizeKeyList($keys);

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function excludeEditableColumns(array $keys): static
    {
        $this->excludedEditableColumns = $this->sanitizeKeyList($keys);

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function whatIfSimulationExcludeColumns(array $keys): static
    {
        $this->whatIfSimulationExcludedColumns = $this->sanitizeKeyList($keys);

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function excludeFilters(array $keys): static
    {
        $this->excludedFilters = $this->sanitizeKeyList($keys);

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
     * Default merge strategy for AI-authored formatting rules: 'merge' (append) or 'replace'.
     */
    public function formattingMergeMode(string $mode = 'merge'): static
    {
        $normalized = strtolower(trim($mode));

        if (! in_array($normalized, ['merge', 'replace'], true)) {
            throw new InvalidArgumentException("Invalid AI formattingMergeMode [{$mode}]. Expected 'merge' or 'replace'.");
        }

        $this->formattingMergeMode = $normalized;

        return $this;
    }

    /**
     * @param  list<string>  $prompts
     */
    public function examplePrompts(array $prompts): static
    {
        $this->examplePrompts = $this->sanitizePromptList($prompts);

        return $this;
    }

    /**
     * @param  list<string>  $prompts
     */
    public function batchEditExamplePrompts(array $prompts): static
    {
        $this->batchEditExamplePrompts = $this->sanitizePromptList($prompts);

        return $this;
    }

    /**
     * Up to 6 sanitized example prompts shown in the AI formatting prompt strip (max 120 chars each).
     *
     * @param  list<string>  $prompts
     */
    public function formattingExamplePrompts(array $prompts): static
    {
        $this->formattingExamplePrompts = $this->sanitizePromptList($prompts);

        return $this;
    }

    /**
     * @param  list<string>  $prompts
     */
    public function formulaExamplePrompts(array $prompts): static
    {
        $this->formulaExamplePrompts = $this->sanitizePromptList($prompts);

        return $this;
    }

    /**
     * @param  list<string>  $prompts
     */
    public function whatIfSimulationExamplePrompts(array $prompts): static
    {
        $this->whatIfSimulationExamplePrompts = $this->sanitizePromptList($prompts);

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

    public function multiLanguage(bool $enabled = true, ?string $responseLocaleMode = null): static
    {
        $this->multiLanguage = $enabled;

        if ($responseLocaleMode !== null) {
            $this->responseLocaleMode($responseLocaleMode);
        }

        return $this;
    }

    public function responseLocaleMode(string $mode = 'table_locale'): static
    {
        $normalized = strtolower(trim($mode));

        if (! in_array($normalized, ['table_locale', 'match_prompt'], true)) {
            throw new InvalidArgumentException(
                "Invalid AI responseLocaleMode [{$mode}]. Expected 'table_locale' or 'match_prompt'."
            );
        }

        $this->responseLocaleMode = $normalized;

        return $this;
    }

    /**
     * @param  list<string>  $locales  BCP-47 tags (e.g. ['en', 'es', 'fr', 'ar', 'pt-BR'])
     */
    public function allowedResponseLocales(array $locales): static
    {
        $normalized = [];

        foreach ($locales as $locale) {
            if (! is_string($locale)) {
                throw new InvalidArgumentException('Allowed AI response locales must be BCP-47 strings.');
            }

            $tag = Bcp47Locale::normalize($locale);

            if ($tag === null) {
                throw new InvalidArgumentException("Invalid BCP-47 locale [{$locale}] in allowedResponseLocales().");
            }

            if (! in_array($tag, $normalized, true)) {
                $normalized[] = $tag;
            }
        }

        $this->allowedResponseLocales = $normalized;

        return $this;
    }

    /**
     * Optional multilingual synonym hints for select/enum filter option values.
     *
     * @param  array<string, array<string, list<string>>>  $synonymsByFilter
     */
    public function enumSynonyms(array $synonymsByFilter): static
    {
        $cleaned = [];

        foreach ($synonymsByFilter as $filterKey => $optionMap) {
            if (! is_string($filterKey) || trim($filterKey) === '' || ! is_array($optionMap)) {
                continue;
            }

            $cleanOptions = [];

            foreach ($optionMap as $optionValue => $aliases) {
                if (! is_scalar($optionValue) || ! is_array($aliases)) {
                    continue;
                }

                $valueKey = (string) $optionValue;
                $cleanAliases = [];

                foreach ($aliases as $alias) {
                    if (! is_scalar($alias)) {
                        continue;
                    }

                    $text = Bcp47Locale::stripUnsafeBidiAndControl((string) $alias);
                    $text = mb_substr(trim($text), 0, 60);

                    if ($text !== '' && ! in_array($text, $cleanAliases, true)) {
                        $cleanAliases[] = $text;
                    }

                    if (count($cleanAliases) >= 12) {
                        break;
                    }
                }

                if ($cleanAliases !== []) {
                    $cleanOptions[$valueKey] = $cleanAliases;
                }
            }

            if ($cleanOptions !== []) {
                $cleaned[trim($filterKey)] = $cleanOptions;
            }
        }

        $this->enumSynonyms = $cleaned;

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

    public function allowsColumnVisibility(): bool
    {
        return $this->columnVisibility;
    }

    public function allowsColumnLayout(): bool
    {
        return $this->columnLayout;
    }

    public function allowsPinRows(): bool
    {
        return $this->pinRows;
    }

    public function getMaxPinRows(): int
    {
        return $this->maxPinRows;
    }

    public function allowsCompareRows(): bool
    {
        return $this->compareRows;
    }

    /**
     * @return list<string>|null
     */
    public function getPinRowSummaryColumns(): ?array
    {
        return $this->pinRowSummaryColumns;
    }

    /**
     * @return list<string>|null
     */
    public function getCompareRowSummaryColumns(): ?array
    {
        return $this->compareRowSummaryColumns;
    }

    public function allowsActions(): bool
    {
        return $this->allowActions;
    }

    public function allowsBulkActions(): bool
    {
        return $this->allowBulkActions;
    }

    public function getActionsAuthorizer(): bool|Closure|null
    {
        return $this->authorizeActions;
    }

    public function getBulkActionsAuthorizer(): bool|Closure|null
    {
        return $this->authorizeBulkActions;
    }

    public function getMaxActionAffectedRows(): int
    {
        return $this->maxActionAffectedRows;
    }

    /**
     * @return list<string>|null
     */
    public function getActionPreviewColumns(): ?array
    {
        return $this->actionPreviewColumns;
    }

    public function getActionTokenTtlSeconds(): int
    {
        return $this->actionTokenTtlSeconds;
    }

    public function requiresTypedConfirmForDanger(): bool
    {
        return $this->requireTypedConfirmForDanger;
    }

    public function allowsBatchEdits(): bool
    {
        return $this->batchEdits;
    }

    public function getMaxBatchEditChanges(): ?int
    {
        return $this->maxBatchEditChanges;
    }

    public function requiresBatchEditTarget(): bool
    {
        return $this->requireBatchEditTarget;
    }

    public function allowsConditionalFormatting(): bool
    {
        return $this->conditionalFormatting;
    }

    public function allowsFormulaColumns(): bool
    {
        return $this->formulaColumns;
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

    public function allowsMultiTurn(): bool
    {
        return $this->multiTurn;
    }

    public function getMaxTurns(): int
    {
        return $this->maxTurns;
    }

    public function allowsOutlierInvestigation(): bool
    {
        return $this->outlierInvestigation;
    }

    public function allowsWhatIfSimulation(): bool
    {
        return $this->whatIfSimulation;
    }

    public function isCapabilityEnabled(string $capability): bool
    {
        return match ($capability) {
            'query' => $this->query,
            'summarize' => $this->summarize,
            'import_assist' => $this->importAssist,
            'pin_rows' => $this->pinRows,
            'compare_rows' => $this->compareRows,
            'actions' => $this->allowActions,
            'bulk_actions' => $this->allowBulkActions,
            'batch_edits' => $this->batchEdits,
            'conditional_formatting' => $this->conditionalFormatting,
            'formula_columns' => $this->formulaColumns,
            'saved_views' => $this->savedViews,
            'quick_create' => $this->quickCreate,
            'export_prefill' => $this->exportPrefill,
            'schedule_prefill' => $this->schedulePrefill,
            'alert_prefill' => $this->alertPrefill,
            'outlier_investigation' => $this->outlierInvestigation,
            'what_if_simulation' => $this->whatIfSimulation,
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

    public function getOutlierCacheTtlSeconds(): int
    {
        if ($this->explicitOutlierCacheTtlSeconds) {
            return $this->outlierCacheTtlSeconds;
        }

        if ($this->explicitCacheTtlSeconds) {
            return $this->cacheTtlSeconds === 0 ? 0 : $this->cacheTtlSeconds;
        }

        return $this->outlierCacheTtlSeconds;
    }

    public function getOutlierMaxProfiledColumns(): int
    {
        return $this->outlierMaxProfiledColumns;
    }

    public function getOutlierMaxCards(): int
    {
        return $this->outlierMaxCards;
    }

    public function getOutlierRowScanCap(): int
    {
        return $this->outlierRowScanCap;
    }

    public function getOutlierSigmaThreshold(): float
    {
        return $this->outlierSigmaThreshold;
    }

    public function getOutlierMaxExecutionMs(): ?int
    {
        return $this->outlierMaxExecutionMs;
    }

    public function getWhatIfSimulationCacheTtlSeconds(): int
    {
        if ($this->explicitWhatIfSimulationCacheTtlSeconds) {
            return $this->whatIfSimulationCacheTtlSeconds;
        }

        if ($this->explicitCacheTtlSeconds) {
            return $this->cacheTtlSeconds === 0 ? 0 : $this->cacheTtlSeconds;
        }

        return $this->whatIfSimulationCacheTtlSeconds;
    }

    public function getWhatIfSimulationMaxRows(): int
    {
        return $this->whatIfSimulationMaxRows;
    }

    public function getWhatIfSimulationMaxGroups(): int
    {
        return $this->whatIfSimulationMaxGroups;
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
    public function getExcludedEditableColumns(): array
    {
        return $this->excludedEditableColumns;
    }

    /**
     * @return list<string>
     */
    public function getWhatIfSimulationExcludedColumns(): array
    {
        return $this->whatIfSimulationExcludedColumns;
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

    public function getFormattingMergeMode(): string
    {
        return $this->formattingMergeMode;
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
    public function getBatchEditExamplePrompts(): array
    {
        return $this->batchEditExamplePrompts;
    }

    /**
     * @return list<string>
     */
    public function getFormattingExamplePrompts(): array
    {
        return $this->formattingExamplePrompts;
    }

    public function getMaxFormulaPreviewRows(): int
    {
        return $this->maxFormulaPreviewRows;
    }

    /**
     * @return list<string>
     */
    public function getFormulaExamplePrompts(): array
    {
        return $this->formulaExamplePrompts;
    }

    /**
     * @return list<string>
     */
    public function getQuickCreateExampleSnippets(): array
    {
        return $this->quickCreateExampleSnippets;
    }

    /**
     * @return list<string>
     */
    public function getWhatIfSimulationExamplePrompts(): array
    {
        return $this->whatIfSimulationExamplePrompts;
    }

    public function getSystemContext(): ?string
    {
        return $this->systemContext;
    }

    /**
     * @param  list<string>|null  $keys
     * @return list<string>|null
     */
    private function sanitizeSummaryColumns(?array $keys): ?array
    {
        if ($keys === null) {
            return null;
        }

        $sanitized = [];

        foreach ($keys as $key) {
            if (! is_scalar($key)) {
                continue;
            }

            $clean = trim((string) $key);

            if ($clean === '' || in_array($clean, $sanitized, true)) {
                continue;
            }

            $sanitized[] = $clean;

            if (count($sanitized) >= 3) {
                break;
            }
        }

        return $sanitized;
    }

    public function allowsMultiLanguage(): bool
    {
        return $this->multiLanguage;
    }

    public function getResponseLocaleMode(): string
    {
        return $this->responseLocaleMode;
    }

    /**
     * @return list<string>
     */
    public function getAllowedResponseLocales(): array
    {
        return $this->allowedResponseLocales;
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    public function getEnumSynonyms(): array
    {
        return $this->enumSynonyms;
    }

    private function resolveCapabilityAuth(string $capability): bool|Closure|null
    {
        return match ($capability) {
            'query' => $this->authorizeQuery,
            'summarize' => $this->authorizeSummarize,
            'import_assist' => $this->authorizeImportAssist,
            'pin_rows' => $this->authorizePinRows,
            'compare_rows' => $this->authorizeCompareRows,
            'actions' => $this->authorizeActions,
            'bulk_actions' => $this->authorizeBulkActions,
            'batch_edits' => $this->authorizeBatchEdits,
            'conditional_formatting' => $this->authorizeConditionalFormatting,
            'formula_columns' => $this->authorizeFormulaColumns,
            'saved_views' => $this->authorizeSavedViews,
            'quick_create' => $this->authorizeQuickCreate,
            'export_prefill' => $this->authorizeExportPrefill,
            'schedule_prefill' => $this->authorizeSchedulePrefill,
            'alert_prefill' => $this->authorizeAlertPrefill,
            'outlier_investigation' => $this->authorizeOutlierInvestigation,
            'what_if_simulation' => $this->authorizeWhatIfSimulation,
            default => null,
        };
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function sanitizeKeyList(array $keys): array
    {
        return array_values(array_unique(array_filter(
            array_map('strval', $keys),
            static fn (string $k): bool => $k !== '',
        )));
    }

    /**
     * @param  list<mixed>  $prompts
     * @return list<string>
     */
    private function sanitizePromptList(array $prompts): array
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

        return $sanitized;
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
