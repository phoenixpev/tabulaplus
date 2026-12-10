<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\Ai\Prompts\AiPromptTemplate;
use Tabula\Contracts\AiPromptLibraryStore;
use Tabula\Enums\ChartType;
use Tabula\Support\Bcp47Locale;
use Tabula\Support\ContainerConfig;

/**
 * Fluent per-table configuration for opt-in schema-constrained AI capabilities, guardrails, privacy, and caching.
 *
 * Note: `dryRunPreview()` intentionally has no separate authorizer; previews inherit the target capability's own authorizer.
 */
class AiConfig
{
    public const int HARD_MAX_PIN_ROWS = 25;

    public const int HARD_MAX_COMPARE_ROWS = 6;

    public const int DEFAULT_MAX_TURNS = 5;

    public const int MAX_ALLOWED_TURNS = 10;

    public const int HARD_MAX_DRILL_DOWN_CANDIDATES = 20;

    protected ?string $driver = null;

    /** @var array<string, string> */
    protected array $modelTiers = [];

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

    protected bool $intentRouting = false;

    protected bool $twoStageSchemas = false;

    protected int $intentRoutingMaxCapabilities = 2;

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

    protected bool $approvalTriage = false;

    protected ?object $approvalTriageChain = null;

    protected bool $diagnostics = false;

    protected bool $chartComposer = false;

    protected bool $compoundProposals = false;

    protected bool $transientHighlights = false;

    protected bool $voiceInput = false;

    protected bool $voiceAutoSubmitToPreview = false;

    protected int $voiceMaxDurationSeconds = 30;

    protected bool $unitGrounding = false;

    protected bool $valueHints = false;

    protected int $maxValueHints = 12;

    protected int $valueHintCacheTtlSeconds = 900;

    protected int $valueHintMinOccurrences = 2;

    protected bool $clarificationChips = false;

    protected float $clarificationConfidenceThreshold = 0.6;

    protected bool $dryRunPreview = false;

    protected int $dryRunPreviewMaxScanRows = 5000;

    protected ?int $dryRunPreviewMaxExecutionMs = null;

    protected int $dryRunPreviewCacheTtlSeconds = 0;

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

    protected bool|Closure|null $authorizeIntentRouting = null;

    protected bool|Closure|null $authorizeFormulaColumns = null;

    protected bool|Closure|null $authorizeSavedViews = null;

    protected bool|Closure|null $authorizeQuickCreate = null;

    protected bool|Closure|null $authorizeExportPrefill = null;

    protected bool|Closure|null $authorizeSchedulePrefill = null;

    protected bool|Closure|null $authorizeAlertPrefill = null;

    protected bool|Closure|null $authorizeOutlierInvestigation = null;

    protected bool|Closure|null $authorizeWhatIfSimulation = null;

    protected bool|Closure|null $authorizeApprovalTriage = null;

    protected bool|Closure|null $authorizeDiagnostics = null;

    protected bool|Closure|null $authorizeChartComposer = null;

    protected bool|Closure|null $authorizeUnitGrounding = null;

    protected bool|Closure|null $authorizeValueHints = null;

    protected bool|Closure|null $authorizeClarificationChips = null;

    protected bool|Closure|null $authorizeCompoundProposals = null;

    /** @var list<ChartType> */
    protected array $chartTypes = [
        ChartType::Bar,
        ChartType::Line,
        ChartType::Area,
        ChartType::Donut,
    ];

    protected int $maxChartBuckets = 25;

    protected bool $allowSeriesBreakdown = true;

    protected string $multiCurrencyChartPolicy = 'split';

    protected bool $requireDeclaredChartsOrGroups = false;

    /** @var list<string> */
    protected array $excludedChartColumns = [];

    protected ?string $throttle = null;

    protected ?int $dailyLimit = null;

    /** @var AiTokenBudgetConfig|Closure(Request): (AiTokenBudgetConfig|bool|null)|bool|null */
    protected AiTokenBudgetConfig|Closure|bool|null $tokenBudget = null;

    /** @var Closure(Request): (string|int|null)|string|null */
    protected Closure|string|null $tenantResolver = null;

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

    protected int $diagnosticsCacheTtlSeconds = 60;

    protected bool $explicitDiagnosticsCacheTtlSeconds = false;

    protected int $diagnosticsMaxMatches = 5;

    protected int $diagnosticsMaxRowKeys = 50;

    protected ?int $diagnosticsMaxExecutionMs = null;

    protected bool $diagnosticsRevealLockHolders = true;

    protected bool $diagnosticsRevealPolicyMessages = false;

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

    protected ?string $approvalTriageAmountColumn = null;

    protected float $approvalTriageAmountDivisor = 1.0;

    protected ?string $approvalTriageCurrencyColumn = null;

    protected string $approvalTriageDefaultCurrency = 'USD';

    /** @var array<string, float> */
    protected array $approvalTriageHighValueThresholds = [];

    protected ?float $approvalTriageDefaultHighValueThreshold = null;

    protected int $approvalTriageDueSoonHours = 24;

    protected int $approvalTriageMaxScanRows = 2000;

    protected int $approvalTriageCacheTtlSeconds = 60;

    protected int $approvalTriageHandoffTtlSeconds = 300;

    /** @var list<string> */
    protected array $approvalTriageExamplePrompts = [];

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

            $diagCacheTtl = $repo->get('tabula.ai.diagnostics_cache_ttl_seconds', 60);
            if (is_numeric($diagCacheTtl)) {
                $this->diagnosticsCacheTtlSeconds = max(0, (int) $diagCacheTtl);
            }

            $diagMaxMs = $repo->get('tabula.ai.diagnostics_max_execution_ms', 3000);
            if (is_numeric($diagMaxMs)) {
                $this->diagnosticsMaxExecutionMs = max(250, min(10000, (int) $diagMaxMs));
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

            $candidateLimit = $repo->get('tabula.ai.row_drill_down_candidate_limit', 10);
            if (is_numeric($candidateLimit)) {
                $this->rowDrillDownCandidateLimit = max(1, min(self::HARD_MAX_DRILL_DOWN_CANDIDATES, (int) $candidateLimit));
            }

            $dueSoonHours = $repo->get('tabula.ai.approval_triage.due_soon_hours', 24);
            if (is_numeric($dueSoonHours)) {
                $this->approvalTriageDueSoonHours = max(1, min(168, (int) $dueSoonHours));
            }

            $hardMaxScan = $repo->get('tabula.ai.approval_triage.hard_max_scan_rows', 10000);
            $hardCap = is_numeric($hardMaxScan) ? max(50, (int) $hardMaxScan) : 10000;

            $maxScanRows = $repo->get('tabula.ai.approval_triage.max_scan_rows', 2000);
            if (is_numeric($maxScanRows)) {
                $this->approvalTriageMaxScanRows = max(50, min($hardCap, (int) $maxScanRows));
            }

            $triageCacheTtl = $repo->get('tabula.ai.approval_triage.cache_ttl_seconds', 60);
            if (is_numeric($triageCacheTtl)) {
                $this->approvalTriageCacheTtlSeconds = max(0, (int) $triageCacheTtl);
            }

            $triageHandoffTtl = $repo->get('tabula.ai.approval_triage.handoff_ttl_seconds', 300);
            if (is_numeric($triageHandoffTtl)) {
                $this->approvalTriageHandoffTtlSeconds = max(30, min(900, (int) $triageHandoffTtl));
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

            $clarificationThreshold = $repo->get('tabula.ai.clarification_chips.confidence_threshold', 0.6);
            if (is_numeric($clarificationThreshold)) {
                $this->clarificationConfidenceThreshold = max(0.0, min(1.0, (float) $clarificationThreshold));
            }

            $dryRunMaxScan = $repo->get('tabula.ai.dry_run_preview.max_scan_rows', 5000);
            if (is_numeric($dryRunMaxScan)) {
                $this->dryRunPreviewMaxScanRows = max(100, min(50_000, (int) $dryRunMaxScan));
            }

            $dryRunMaxMs = $repo->get('tabula.ai.dry_run_preview.max_execution_ms');
            if (is_numeric($dryRunMaxMs) && (int) $dryRunMaxMs > 0) {
                $this->dryRunPreviewMaxExecutionMs = max(100, min(5_000, (int) $dryRunMaxMs));
            }

            $dryRunCacheTtl = $repo->get('tabula.ai.dry_run_preview.cache_ttl_seconds', 0);
            if (is_numeric($dryRunCacheTtl)) {
                $this->dryRunPreviewCacheTtlSeconds = max(0, min(600, (int) $dryRunCacheTtl));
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

    /**
     * Per-table capability -> tier ('routing'|'fast'|'reasoning') or literal model id.
     * Passing null clears the override for that capability.
     */
    public function modelTier(string $capability, AiModelTier|string|null $tierOrModel): static
    {
        $key = strtolower(trim($capability));

        if (preg_match('/^[a-z_]{2,32}$/', $key) !== 1) {
            throw new InvalidArgumentException("Invalid AI capability [{$capability}] in modelTier().");
        }

        $value = $tierOrModel instanceof AiModelTier ? $tierOrModel->value : $tierOrModel;
        $value = is_string($value) ? trim($value) : null;

        if ($value === null || $value === '') {
            unset($this->modelTiers[$key]);

            return $this;
        }

        if (AiModelTier::tryFromLoose($value) === null
            && preg_match(AiModelTierResolver::MODEL_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException("Invalid AI model tier or id [{$value}] for [{$key}].");
        }

        $this->modelTiers[$key] = $value;

        return $this;
    }

    public function getModelTier(string $capability): ?string
    {
        return $this->modelTiers[strtolower(trim($capability))] ?? null;
    }

    /** @return array<string, string> */
    public function getModelTiers(): array
    {
        return $this->modelTiers;
    }

    /**
     * Effective model id for a capability, or null to keep drivers.<driver>.model untouched.
     */
    public function modelFor(string $capability, ?string $driver = null): ?string
    {
        return (new AiModelTierResolver)->resolve($this, $capability, $driver);
    }

    public function modelTierName(string $capability): ?string
    {
        return (new AiModelTierResolver)->resolveTierName($this, $capability);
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

    public function rowDrillDown(bool $enabled = true): static
    {
        $this->rowDrillDown = $enabled;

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

    public function intentRouting(bool $enabled = true, ?int $maxCapabilities = null): static
    {
        $this->intentRouting = $enabled;

        if ($maxCapabilities !== null) {
            $this->intentRoutingMaxCapabilities = max(1, min(4, $maxCapabilities));
        }

        return $this;
    }

    /** Server-side stage-2 dispatch. Only meaningful when intentRouting() is enabled. */
    public function twoStageSchemas(bool $enabled = true): static
    {
        $this->twoStageSchemas = $enabled;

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

    public function outlierInvestigation(bool $enabled = true): static
    {
        $this->outlierInvestigation = $enabled;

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

    public function formulaColumns(bool $enabled = true): static
    {
        $this->formulaColumns = $enabled;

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

    public function whatIfSimulation(bool $enabled = true): static
    {
        $this->whatIfSimulation = $enabled;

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

    public function approvalTriage(bool $enabled = true, ?object $chain = null): static
    {
        $this->approvalTriage = $enabled;

        if ($chain !== null || ! $enabled) {
            $this->approvalTriageChain = $chain;
        }

        return $this;
    }

    public function diagnostics(bool $enabled = true): static
    {
        $this->diagnostics = $enabled;

        return $this;
    }

    public function chartComposer(bool $enabled = true): static
    {
        $this->chartComposer = $enabled;

        return $this;
    }

    public function compoundProposals(bool $enabled = true): static
    {
        $this->compoundProposals = $enabled;

        return $this;
    }

    public function transientHighlights(bool $enabled = true): static
    {
        $this->transientHighlights = $enabled;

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

    public function unitGrounding(bool $enabled = true): static
    {
        $this->unitGrounding = $enabled;

        return $this;
    }

    public function valueHints(
        bool $enabled = true,
        ?int $maxValues = null,
        ?int $ttlSeconds = null,
        ?int $minOccurrences = null,
    ): static {
        $this->valueHints = $enabled;

        if ($maxValues !== null) {
            $this->maxValueHints = max(1, min(20, $maxValues));
        }

        if ($ttlSeconds !== null) {
            $this->valueHintCacheTtlSeconds = max(0, min(86400, $ttlSeconds));
        }

        if ($minOccurrences !== null) {
            $this->valueHintMinOccurrences = max(1, min(5, $minOccurrences));
        }

        return $this;
    }

    public function clarificationChips(bool $enabled = true, ?float $confidenceThreshold = null): static
    {
        $this->clarificationChips = $enabled;

        if ($confidenceThreshold !== null) {
            $this->clarificationConfidenceThreshold = max(0.0, min(1.0, $confidenceThreshold));
        }

        return $this;
    }

    public function authorizeUnitGrounding(bool|Closure $callback): static
    {
        $this->authorizeUnitGrounding = $callback;

        return $this;
    }

    public function authorizeValueHints(bool|Closure $callback): static
    {
        $this->authorizeValueHints = $callback;

        return $this;
    }

    public function authorizeClarificationChips(bool|Closure $callback): static
    {
        $this->authorizeClarificationChips = $callback;

        return $this;
    }

    /**
     * Opt-in read-only impact previews (row-match counts) for AI proposals before Apply.
     * Defaults: 5000 scanned rows, statement timeout inherited from tabula.guardrails, no caching.
     */
    public function dryRunPreview(
        bool $enabled = true,
        ?int $maxScanRows = null,
        ?int $maxExecutionMs = null,
        ?int $cacheTtlSeconds = null,
    ): static {
        $this->dryRunPreview = $enabled;

        if ($maxScanRows !== null) {
            $this->dryRunPreviewMaxScanRows = max(100, min(50_000, $maxScanRows));
        }

        if ($maxExecutionMs !== null) {
            $this->dryRunPreviewMaxExecutionMs = max(100, min(5_000, $maxExecutionMs));
        }

        if ($cacheTtlSeconds !== null) {
            $this->dryRunPreviewCacheTtlSeconds = max(0, min(600, $cacheTtlSeconds));
        }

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

    public function authorizeApprovalTriage(bool|Closure $callback): static
    {
        $this->authorizeApprovalTriage = $callback;

        return $this;
    }

    public function authorizeSavedViews(bool|Closure $callback): static
    {
        $this->authorizeSavedViews = $callback;

        return $this;
    }

    public function authorizeDiagnostics(bool|Closure $callback): static
    {
        $this->authorizeDiagnostics = $callback;

        return $this;
    }

    public function authorizeCompareRows(bool|Closure $callback): static
    {
        $this->authorizeCompareRows = $callback;

        return $this;
    }

    public function authorizeChartComposer(bool|Closure $callback): static
    {
        $this->authorizeChartComposer = $callback;

        return $this;
    }

    public function authorizeCompoundProposals(bool|Closure $callback): static
    {
        $this->authorizeCompoundProposals = $callback;

        return $this;
    }

    public function authorizeQuickCreate(bool|Closure $callback): static
    {
        $this->authorizeQuickCreate = $callback;

        return $this;
    }

    public function approvalTriageAmountColumn(
        ?string $column,
        int|float $divisor = 1,
        ?string $currencyColumn = null,
        string $defaultCurrency = 'USD',
    ): static {
        $this->approvalTriageAmountColumn = is_string($column) && trim($column) !== '' ? trim($column) : null;
        $this->approvalTriageAmountDivisor = (float) $divisor > 0.0 ? (float) $divisor : 1.0;
        $this->approvalTriageCurrencyColumn = is_string($currencyColumn) && trim($currencyColumn) !== '' ? trim($currencyColumn) : null;
        $cleanCurrency = strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', trim($defaultCurrency)), 0, 6));
        $this->approvalTriageDefaultCurrency = $cleanCurrency !== '' ? $cleanCurrency : 'USD';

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

    /**
     * @param  array<string, int|float>  $thresholdsByCurrency
     */
    public function approvalTriageHighValueThresholds(array $thresholdsByCurrency, ?float $defaultThreshold = null): static
    {
        $normalized = [];

        foreach ($thresholdsByCurrency as $currency => $threshold) {
            if (! is_string($currency) || ! is_numeric($threshold)) {
                continue;
            }

            $code = strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', trim($currency)), 0, 6));

            if ($code === '' || (float) $threshold < 0.0) {
                continue;
            }

            $normalized[$code] = (float) $threshold;
        }

        $this->approvalTriageHighValueThresholds = $normalized;
        $this->approvalTriageDefaultHighValueThreshold = ($defaultThreshold !== null && $defaultThreshold >= 0.0)
            ? (float) $defaultThreshold
            : null;

        return $this;
    }

    public function approvalTriageDueSoonHours(int $hours): static
    {
        $this->approvalTriageDueSoonHours = max(1, min(168, $hours));

        return $this;
    }

    public function approvalTriageMaxScanRows(int $maxRows): static
    {
        $hardMax = max(50, ContainerConfig::int('tabula.ai.approval_triage.hard_max_scan_rows', 10000, 50));
        $this->approvalTriageMaxScanRows = max(50, min($hardMax, $maxRows));

        return $this;
    }

    public function approvalTriageCacheTtlSeconds(int $seconds): static
    {
        $this->approvalTriageCacheTtlSeconds = max(0, $seconds);

        return $this;
    }

    public function approvalTriageHandoffTtlSeconds(int $seconds): static
    {
        $this->approvalTriageHandoffTtlSeconds = max(30, min(900, $seconds));

        return $this;
    }

    /**
     * @param  list<string>  $prompts
     */
    public function approvalTriageExamplePrompts(array $prompts): static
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

            if (count($sanitized) >= 4) {
                break;
            }
        }

        $this->approvalTriageExamplePrompts = $sanitized;

        return $this;
    }

    /**
     * @param  list<ChartType|string>  $types
     */
    public function chartTypes(array $types): static
    {
        $resolved = [];

        foreach ($types as $type) {
            if ($type instanceof ChartType) {
                $resolved[$type->value] = $type;

                continue;
            }

            if (! is_scalar($type)) {
                continue;
            }

            $normalized = strtolower(trim((string) $type));

            if ($normalized === 'pie') {
                $resolved[ChartType::Donut->value] = ChartType::Donut;

                continue;
            }

            $enum = ChartType::tryFrom($normalized);

            if ($enum !== null) {
                $resolved[$enum->value] = $enum;
            }
        }

        if ($resolved === []) {
            throw new InvalidArgumentException('AiConfig::chartTypes() requires at least one valid ChartType.');
        }

        $this->chartTypes = array_values($resolved);

        return $this;
    }

    public function maxChartBuckets(int $max): static
    {
        $globalMax = ContainerConfig::int('tabula.charts.max_buckets', 60, min: 1);
        $this->maxChartBuckets = max(1, min($globalMax, max(2, $max)));

        return $this;
    }

    public function allowSeriesBreakdown(bool $enabled = true): static
    {
        $this->allowSeriesBreakdown = $enabled;

        return $this;
    }

    public function multiCurrencyChartPolicy(string $policy = 'split'): static
    {
        $normalized = strtolower(trim($policy));

        if (! in_array($normalized, ['split', 'require_filter'], true)) {
            throw new InvalidArgumentException("Invalid multiCurrencyChartPolicy [{$policy}]. Expected 'split' or 'require_filter'.");
        }

        $this->multiCurrencyChartPolicy = $normalized;

        return $this;
    }

    public function requireDeclaredChartsOrGroups(bool $required = true): static
    {
        $this->requireDeclaredChartsOrGroups = $required;

        return $this;
    }

    /**
     * @param  list<string>  $keys
     */
    public function excludeChartColumns(array $keys): static
    {
        $this->excludedChartColumns = array_values(array_unique(array_filter(
            array_map('strval', $keys),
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

    public function authorizeIntentRouting(bool|Closure $callback): static
    {
        $this->authorizeIntentRouting = $callback;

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

    public function diagnosticsCacheTtlSeconds(int $seconds): static
    {
        $this->diagnosticsCacheTtlSeconds = max(0, $seconds);
        $this->explicitDiagnosticsCacheTtlSeconds = true;

        return $this;
    }

    public function quickCreateCacheTtlSeconds(int $seconds): static
    {
        $this->quickCreateCacheTtlSeconds = max(0, $seconds);

        return $this;
    }

    public function diagnosticsMaxMatches(int $max): static
    {
        $this->diagnosticsMaxMatches = max(1, min(10, $max));

        return $this;
    }

    public function outlierCacheTtlSeconds(int $seconds): static
    {
        $this->outlierCacheTtlSeconds = max(0, $seconds);
        $this->explicitOutlierCacheTtlSeconds = true;

        return $this;
    }

    public function diagnosticsMaxRowKeys(int $max): static
    {
        $this->diagnosticsMaxRowKeys = max(1, min(100, $max));

        return $this;
    }

    public function outlierMaxProfiledColumns(int $max): static
    {
        $this->outlierMaxProfiledColumns = max(1, min(20, $max));

        return $this;
    }

    public function diagnosticsMaxExecutionMs(?int $ms): static
    {
        $this->diagnosticsMaxExecutionMs = $ms !== null ? max(250, min(10000, $ms)) : null;

        return $this;
    }

    public function outlierMaxCards(int $max): static
    {
        $this->outlierMaxCards = max(1, min(5, $max));

        return $this;
    }

    public function diagnosticsRevealLockHolders(bool $reveal = true): static
    {
        $this->diagnosticsRevealLockHolders = $reveal;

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

    public function diagnosticsRevealPolicyMessages(bool $reveal = true): static
    {
        $this->diagnosticsRevealPolicyMessages = $reveal;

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

    public function promptLibrary(bool $enabled = true): static
    {
        $this->promptLibrary = $enabled;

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

    public function allowsIntentRouting(): bool
    {
        return $this->intentRouting;
    }

    public function usesTwoStageSchemas(): bool
    {
        return $this->intentRouting && $this->twoStageSchemas;
    }

    public function getIntentRoutingMaxCapabilities(): int
    {
        return max(1, min(4, $this->intentRoutingMaxCapabilities));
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

    public function allowsApprovalTriage(): bool
    {
        return $this->approvalTriage;
    }

    public function getApprovalTriageChain(): ?object
    {
        return $this->approvalTriageChain;
    }

    /**
     * @return array{column: string|null, divisor: float, currency_column: string|null, default_currency: string}
     */
    public function getApprovalTriageAmountConfig(): array
    {
        return [
            'column' => $this->approvalTriageAmountColumn,
            'divisor' => $this->approvalTriageAmountDivisor,
            'currency_column' => $this->approvalTriageCurrencyColumn,
            'default_currency' => $this->approvalTriageDefaultCurrency,
        ];
    }

    /**
     * @return array<string, float>
     */
    public function getApprovalTriageHighValueThresholds(): array
    {
        return $this->approvalTriageHighValueThresholds;
    }

    public function getApprovalTriageDefaultHighValueThreshold(): ?float
    {
        return $this->approvalTriageDefaultHighValueThreshold;
    }

    public function getApprovalTriageDueSoonHours(): int
    {
        return $this->approvalTriageDueSoonHours;
    }

    public function getApprovalTriageMaxScanRows(): int
    {
        return $this->approvalTriageMaxScanRows;
    }

    public function getApprovalTriageCacheTtlSeconds(): int
    {
        return $this->approvalTriageCacheTtlSeconds;
    }

    public function getApprovalTriageHandoffTtlSeconds(): int
    {
        return $this->approvalTriageHandoffTtlSeconds;
    }

    /**
     * @return list<string>
     */
    public function getApprovalTriageExamplePrompts(): array
    {
        return $this->approvalTriageExamplePrompts;
    }

    public function allowsDiagnostics(): bool
    {
        return $this->diagnostics;
    }

    public function allowsChartComposer(): bool
    {
        return $this->chartComposer;
    }

    public function allowsCompoundProposals(): bool
    {
        return $this->compoundProposals;
    }

    public function allowsTransientHighlights(): bool
    {
        return $this->transientHighlights;
    }

    /**
     * @return list<ChartType>
     */
    public function getChartTypes(): array
    {
        return $this->chartTypes;
    }

    public function getMaxChartBuckets(): int
    {
        return $this->maxChartBuckets;
    }

    public function allowsSeriesBreakdown(): bool
    {
        return $this->allowSeriesBreakdown;
    }

    public function getMultiCurrencyChartPolicy(): string
    {
        return $this->multiCurrencyChartPolicy;
    }

    public function requiresDeclaredChartsOrGroups(): bool
    {
        return $this->requireDeclaredChartsOrGroups;
    }

    /**
     * @return list<string>
     */
    public function getExcludedChartColumns(): array
    {
        return $this->excludedChartColumns;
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

    public function allowsUnitGrounding(): bool
    {
        return $this->unitGrounding;
    }

    public function allowsValueHints(): bool
    {
        return $this->valueHints;
    }

    public function getMaxValueHints(): int
    {
        return $this->maxValueHints;
    }

    public function getValueHintCacheTtlSeconds(): int
    {
        return $this->valueHintCacheTtlSeconds;
    }

    public function getValueHintMinOccurrences(): int
    {
        return $this->valueHintMinOccurrences;
    }

    public function allowsClarificationChips(): bool
    {
        return $this->clarificationChips;
    }

    public function getClarificationConfidenceThreshold(): float
    {
        return $this->clarificationConfidenceThreshold;
    }

    public function allowsDryRunPreview(): bool
    {
        return $this->dryRunPreview;
    }

    public function getDryRunPreviewMaxScanRows(): int
    {
        return $this->dryRunPreviewMaxScanRows;
    }

    /**
     * Explicit per-table override, else the global statement timeout, else null (no timeout).
     */
    public function getDryRunPreviewMaxExecutionMs(): ?int
    {
        if ($this->dryRunPreviewMaxExecutionMs !== null) {
            return $this->dryRunPreviewMaxExecutionMs;
        }

        $global = ContainerConfig::int('tabula.guardrails.max_execution_ms', 0, min: 0);

        return $global > 0 ? $global : null;
    }

    public function getDryRunPreviewCacheTtlSeconds(): int
    {
        if ($this->dryRunPreviewCacheTtlSeconds > 0) {
            return $this->dryRunPreviewCacheTtlSeconds;
        }

        // Deliberately does NOT inherit cache_ttl_seconds: counts go stale faster than proposals.
        return 0;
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
            'intent_routing' => $this->intentRouting,
            'formula_columns' => $this->formulaColumns,
            'saved_views' => $this->savedViews,
            'quick_create' => $this->quickCreate,
            'export_prefill' => $this->exportPrefill,
            'schedule_prefill' => $this->schedulePrefill,
            'alert_prefill' => $this->alertPrefill,
            'outlier_investigation' => $this->outlierInvestigation,
            'what_if_simulation' => $this->whatIfSimulation,
            'row_drill_down' => $this->rowDrillDown,
            'approval_triage' => $this->approvalTriage,
            'diagnostics' => $this->diagnostics,
            'chart_composer' => $this->chartComposer,
            'unit_grounding' => $this->unitGrounding,
            'value_hints' => $this->valueHints,
            'clarification_chips' => $this->clarificationChips,
            'dry_run_preview' => $this->dryRunPreview,
            'compound_proposals' => $this->compoundProposals,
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

    public function getDiagnosticsCacheTtlSeconds(): int
    {
        if ($this->explicitDiagnosticsCacheTtlSeconds) {
            return $this->diagnosticsCacheTtlSeconds;
        }

        if ($this->explicitCacheTtlSeconds) {
            return $this->cacheTtlSeconds === 0 ? 0 : $this->cacheTtlSeconds;
        }

        return $this->diagnosticsCacheTtlSeconds;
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

    public function getDiagnosticsMaxMatches(): int
    {
        return $this->diagnosticsMaxMatches;
    }

    public function getDiagnosticsMaxRowKeys(): int
    {
        return $this->diagnosticsMaxRowKeys;
    }

    public function getDiagnosticsMaxExecutionMs(): ?int
    {
        return $this->diagnosticsMaxExecutionMs;
    }

    public function shouldRevealDiagnosticLockHolders(): bool
    {
        return $this->diagnosticsRevealLockHolders;
    }

    public function shouldRevealDiagnosticPolicyMessages(): bool
    {
        return $this->diagnosticsRevealPolicyMessages;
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
            'pin_rows' => $this->authorizePinRows,
            'compare_rows' => $this->authorizeCompareRows,
            'actions' => $this->authorizeActions,
            'bulk_actions' => $this->authorizeBulkActions,
            'batch_edits' => $this->authorizeBatchEdits,
            'conditional_formatting' => $this->authorizeConditionalFormatting,
            'intent_routing' => $this->authorizeIntentRouting,
            'formula_columns' => $this->authorizeFormulaColumns,
            'saved_views' => $this->authorizeSavedViews,
            'quick_create' => $this->authorizeQuickCreate,
            'export_prefill' => $this->authorizeExportPrefill,
            'schedule_prefill' => $this->authorizeSchedulePrefill,
            'alert_prefill' => $this->authorizeAlertPrefill,
            'outlier_investigation' => $this->authorizeOutlierInvestigation,
            'what_if_simulation' => $this->authorizeWhatIfSimulation,
            'row_drill_down' => $this->authorizeRowDrillDown,
            'approval_triage' => $this->authorizeApprovalTriage,
            'diagnostics' => $this->authorizeDiagnostics,
            'chart_composer' => $this->authorizeChartComposer,
            'unit_grounding' => $this->authorizeUnitGrounding,
            'value_hints' => $this->authorizeValueHints,
            'clarification_chips' => $this->authorizeClarificationChips,
            'compound_proposals' => $this->authorizeCompoundProposals,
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
