<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Cache\RateLimiter;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Ai\DTO\AiIntentRouteDriverResponse;
use Tabula\Ai\DTO\AiIntentRouteRequest;
use Tabula\Ai\DTO\AiIntentRouteResult;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\TokenBudgets\AiTokenBudgetEnforcer;
use Tabula\Components\ExpandableRow;
use Tabula\Contracts\TableAiRouterDriver;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\AiTokenBudgetExceededException;
use Tabula\Security\ActorResolver;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Throwable;
use WeakMap;

/**
 * Stage-1 AI intent router: builds the actor-authorized capability catalog (with zero column
 * metadata or row data), invokes TableAiRouterDriver when available, sanitizes untrusted output
 * against the server allowlist, and falls back deterministically to keyword classification.
 */
final class TableAiIntentRouter
{
    public const int HARD_MAX_CAPABILITIES = 4;

    /** @var list<string> */
    public const array CATALOG = [
        'conditional_formatting',
        'query',
        'action',
        'batch_edits',
        'formula',
        'saved_view',
        'quick_create',
        'summarize',
        'investigate',
        'approval_triage',
        'diagnose',
        'what_if',
    ];

    private const float KEYWORD_THRESHOLD = 0.35;

    /** @var array<string, string> */
    private const array HINTS = [
        'query' => 'filter, sort, group, search, paginate, or reshape the table view',
        'conditional_formatting' => 'highlight rows or cells with tones, palettes, badges, icons, bold or strike-through',
        'action' => 'run a configured row or bulk action on selected or matching rows',
        'batch_edits' => 'stage bulk changes to editable cell values',
        'formula' => 'author a computed formula column',
        'saved_view' => 'create or update a saved view (name, filters, sharing)',
        'quick_create' => 'pre-fill the quick-create form from a free-text snippet',
        'summarize' => 'summarise the current filtered view for a stakeholder',
        'investigate' => 'investigate outliers, anomalies, or data-quality issues',
        'approval_triage' => 'triage a pending approval queue',
        'diagnose' => 'explain why a record is missing or an action is disabled',
        'what_if' => 'simulate a read-only what-if change and show its impact',
    ];

    /** @var WeakMap<Request, array<string, array<string, array{key: string, hint: string}>>>|null */
    private static ?WeakMap $requestCapabilityCache = null;

    public function __construct(
        private readonly AiManager $aiManager,
        private readonly ?AiActionCatalogBuilder $actionCatalogBuilder = null,
        private readonly ?AiTokenBudgetEnforcer $budgetEnforcer = null,
        private readonly ?ActorResolver $actorResolver = null,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$requestCapabilityCache === null) {
            return;
        }

        if ($request === null) {
            self::$requestCapabilityCache = null;

            return;
        }

        unset(self::$requestCapabilityCache[$request]);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $options
     * @return array<string, array{key: string, hint: string}> gated + input-complete capabilities
     */
    public function capabilities(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        array $options = [],
        bool $fresh = false,
    ): array {
        self::$requestCapabilityCache ??= new WeakMap;

        $user = $request->user();
        $userKey = $user !== null && method_exists($user, 'getAuthIdentifier')
            ? (is_object($user) ? spl_object_id($user).':' : '').(string) $user->getAuthIdentifier()
            : 'guest';

        $cacheKey = implode("\0", [
            spl_object_id($table),
            spl_object_id($config),
            spl_object_id($aiConfig),
            $userKey,
        ]);

        $bucket = self::$requestCapabilityCache[$request] ?? [];

        if (! $fresh && isset($bucket[$cacheKey])) {
            return $bucket[$cacheKey];
        }

        $resolved = $this->resolveCapabilities($table, $config, $aiConfig, $request);

        $bucket = self::$requestCapabilityCache[$request] ?? [];
        $bucket[$cacheKey] = $resolved;
        self::$requestCapabilityCache[$request] = $bucket;

        return $resolved;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  array<string, mixed>  $options
     */
    public function route(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $prompt,
        array $options = [],
    ): AiIntentRouteResult {
        $capabilities = $this->capabilities($table, $config, $aiConfig, $request, $options);

        if ($capabilities === []) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $maxCapabilities = max(1, min(self::HARD_MAX_CAPABILITIES, $aiConfig->getIntentRoutingMaxCapabilities()));
        $history = $this->extractHistory($options['history'] ?? [], $aiConfig->getMaxPromptLength());

        $routeRequest = new AiIntentRouteRequest(
            tableName: $table->name(),
            prompt: $prompt,
            capabilities: array_values($capabilities),
            history: $history,
            maxCapabilities: $maxCapabilities,
        );

        $schemaHash = $routeRequest->schemaHash();
        $dispatch = $aiConfig->usesTwoStageSchemas() ? 'server' : 'client';
        $driverName = $this->aiManager->resolveDriverName($config);
        $driver = $this->aiManager->forTable($config);

        $excluded = [];
        $alternatives = [];
        $selected = [];
        $confidence = 0.0;
        $reason = '';
        $routedBy = 'fallback';
        $degraded = null;
        $usage = null;
        $model = null;

        if ($driver instanceof TableAiRouterDriver) {
            try {
                $metered = $this->invokeRouterDriver(
                    table: $table,
                    aiConfig: $aiConfig,
                    request: $request,
                    driverName: $driverName,
                    driver: $driver,
                    routeRequest: $routeRequest,
                );
                $rawResponse = $metered['response'];
                $usage = $metered['usage'];
                $model = $rawResponse->model ?? $this->resolveDriverModel($driverName);

                $sanitized = $this->sanitize($rawResponse, $capabilities, $maxCapabilities);
                $excluded = $sanitized['excluded'];

                if ($sanitized['invalid']) {
                    $degraded = 'invalid_driver_output';
                } elseif ($sanitized['capabilities'] !== []) {
                    $selected = $sanitized['capabilities'];
                    $alternatives = $sanitized['alternatives'];
                    $confidence = $sanitized['confidence'];
                    $reason = $sanitized['reason'];
                    $routedBy = 'driver';
                } else {
                    $degraded = 'no_match';
                }
            } catch (AiRateLimitException|AiTokenBudgetExceededException) {
                $degraded = 'budget';
            } catch (AiDriverUnavailableException|AiProposalException $e) {
                throw $e->withContext(
                    provider: $e->provider ?? $driverName,
                    model: $e->model ?? $this->resolveDriverModel($driverName),
                );
            } catch (Throwable $e) {
                throw AiProposalException::driverError(
                    message: "AI driver '{$driverName}' encountered an error while processing your request.",
                    previous: $e,
                    provider: $driverName,
                    model: $this->resolveDriverModel($driverName),
                    reason: 'upstream_error',
                    detail: $e->getMessage(),
                );
            }
        } else {
            $degraded = 'driver_unavailable';
        }

        if ($selected === []) {
            $scored = $this->scoreKeywords($prompt, $capabilities);

            if ($scored !== []) {
                $selected = array_slice(array_keys($scored), 0, $maxCapabilities);
                $confidence = $scored[$selected[0]];
                $routedBy = 'fallback';
                $reason = 'Matched request keywords deterministically.';
            } elseif (isset($capabilities['query'])) {
                $selected = ['query'];
                $confidence = 0.0;
                $routedBy = 'fallback';
                $degraded ??= 'no_match';
                $reason = 'Defaulted to query capability.';
            } else {
                throw AiProposalException::emptyProposal(
                    reason: 'ai_route_no_capability',
                    provider: $driverName,
                    model: $model ?? $this->resolveDriverModel($driverName),
                    message: trans('tabula::tabula.ai.route.no_capability'),
                );
            }
        }

        return new AiIntentRouteResult(
            routeId: 'rt_'.(string) Str::ulid(),
            capabilities: $selected,
            alternatives: $alternatives,
            excluded: $excluded,
            primary: $selected[0],
            confidence: $confidence,
            reason: $reason,
            routedBy: $routedBy,
            dispatch: $dispatch,
            degraded: $degraded,
            schemaHash: $schemaHash,
            cached: false,
            usage: $usage,
            model: $model,
        );
    }

    /**
     * Pure deterministic keyword classifier (used both directly in unit tests and as fallback).
     *
     * @param  array<string, array{key: string, hint: string}>  $capabilities
     * @return list<string>
     */
    public function classifyByKeywords(string $prompt, array $capabilities, int $maxCapabilities = 2): array
    {
        $max = max(1, min(self::HARD_MAX_CAPABILITIES, $maxCapabilities));
        $scored = $this->scoreKeywords($prompt, $capabilities);

        return array_slice(array_keys($scored), 0, $max);
    }

    /**
     * @param  array<string, array{key: string, hint: string}>  $capabilities
     * @return array<string, float>
     */
    private function scoreKeywords(string $prompt, array $capabilities): array
    {
        $normalized = mb_strtolower($prompt, 'UTF-8');

        if (trim($normalized) === '') {
            return [];
        }

        $scores = [];

        foreach (self::CATALOG as $index => $token) {
            if (! isset($capabilities[$token])) {
                continue;
            }

            $score = $this->scoreToken($token, $normalized);

            if ($score >= self::KEYWORD_THRESHOLD) {
                $scores[$token] = [
                    'score' => min(1.0, $score),
                    'order' => $index,
                ];
            }
        }

        uasort($scores, static function (array $a, array $b): int {
            $cmp = $b['score'] <=> $a['score'];

            return $cmp !== 0 ? $cmp : ($a['order'] <=> $b['order']);
        });

        $result = [];

        foreach ($scores as $token => $meta) {
            $result[$token] = $meta['score'];
        }

        return $result;
    }

    private function scoreToken(string $token, string $normalizedPrompt): float
    {
        $score = 0.0;

        switch ($token) {
            case 'conditional_formatting':
                if (preg_match('/\b(highlight|highlights|colour|color|badge|tone|amber|emerald|rose|indigo|violet|teal|strikethrough|line.?through|bold|italic|dim|flag)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                if (preg_match('/\b(format|formatting|emphasis|accent)\b/iu', $normalizedPrompt) === 1) {
                    $score += 0.5;
                }
                break;

            case 'query':
                if (preg_match('/\b(show|list|filter|where|sort|order by|group by|search|find|between|top \d+|last \d+ (days|weeks|months)|from .* to .*)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                if (preg_match('/\b(over|under|above|below|at least|at most)\s*[$€£]?\s*\d/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;

            case 'action':
                if (preg_match('/\b(run|apply|execute|approve|reject|cancel|close|archive|assign|notify)\b/iu', $normalizedPrompt) === 1
                    && preg_match('/\b(action|actions|selected|selection|rows?)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;

            case 'batch_edits':
                if (preg_match('/\b(set|change|update|rename|fill|replace)\b/iu', $normalizedPrompt) === 1
                    && preg_match('/\b(all|every|selected|matching|top \d+)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;

            case 'formula':
                if (preg_match('/\b(formula|calculated|computed|expression|derived|column that)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;

            case 'saved_view':
                if (preg_match('/\b(save|pin|share)\b/iu', $normalizedPrompt) === 1
                    && preg_match('/\b(view|views|filter set)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;

            case 'quick_create':
                if (preg_match('/\b(new|create|add)\b/iu', $normalizedPrompt) === 1
                    && preg_match('/\b(order|row|record|invoice|customer|entry|item)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;

            case 'summarize':
                if (preg_match('/\b(summari[sz]e|summary|overview|brief|executive|headline|takeaways?|tl;?dr)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;

            case 'investigate':
                if (preg_match('/\b(outlier|outliers|anomal\w*|spike|unusual|data.?quality|duplicate|missing values?)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;

            case 'approval_triage':
                if (preg_match('/\b(approval|approvals|pending approval|triage|queue|maker.?checker)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;

            case 'diagnose':
                if (preg_match('/\b(why|missing|disabled|can\'?t see|cannot see|not visible|not available|greyed)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;

            case 'what_if':
                if (preg_match('/\b(what if|what-if|impact|simulate|simulation|scenario)\b/iu', $normalizedPrompt) === 1) {
                    $score += 1.0;
                }
                break;
        }

        return min(1.0, $score);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array<string, array{key: string, hint: string}>
     */
    private function resolveCapabilities(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): array {
        $actionCatalogBuilder = $this->resolveActionCatalogBuilder();

        $canQuery = PolicyResolver::authorizeAi($aiConfig, 'query', $table, $config, $request)
            || PolicyResolver::authorizeAi($aiConfig, 'pin_rows', $table, $config, $request)
            || PolicyResolver::authorizeAi($aiConfig, 'compare_rows', $table, $config, $request)
            || PolicyResolver::authorizeAi($aiConfig, 'export_prefill', $table, $config, $request)
            || PolicyResolver::authorizeAi($aiConfig, 'schedule_prefill', $table, $config, $request)
            || PolicyResolver::authorizeAi($aiConfig, 'alert_prefill', $table, $config, $request)
            || (PolicyResolver::authorizeAi($aiConfig, 'row_drill_down', $table, $config, $request)
                && ($table->rowComponent() instanceof ExpandableRow || $aiConfig->getRowDrillDownLinkBusMode() !== 'disabled'));

        $canFormatting = PolicyResolver::authorizeAi($aiConfig, 'conditional_formatting', $table, $config, $request);

        $canAction = $table->dataSource() === null
            && (($aiConfig->allowsActions() && $actionCatalogBuilder->hasAnyCallableAction($table, $config, $aiConfig, $request, 'row'))
                || ($aiConfig->allowsBulkActions() && $actionCatalogBuilder->hasAnyCallableAction($table, $config, $aiConfig, $request, 'bulk')));

        $canBatchEdits = PolicyResolver::authorizeAi($aiConfig, 'batch_edits', $table, $config, $request);

        $canFormula = PolicyResolver::authorizeAi($aiConfig, 'formula_columns', $table, $config, $request);

        $canSavedView = $config->allowsSavedViews()
            && $config->getPreferenceDriver() !== 'null'
            && ! ($config->getPreferenceDriver() === 'database' && $request->user() === null)
            && $aiConfig->allowsSavedViews()
            && PolicyResolver::authorizeAi($aiConfig, 'saved_views', $table, $config, $request);

        $canQuickCreate = false;
        if ($aiConfig->allowsQuickCreate()) {
            $quickCreate = $table->quickCreate();
            if ($quickCreate instanceof QuickCreateConfig
                && $quickCreate->getFields() !== []
                && PolicyResolver::authorizeQuickCreate($quickCreate, $table, $config, $request)
                && PolicyResolver::authorizeAi($aiConfig, 'quick_create', $table, $config, $request)
            ) {
                $container = Container::getInstance();
                $sanitizer = $container->bound(AiSchemaSanitizer::class)
                    ? $container->make(AiSchemaSanitizer::class)
                    : new AiSchemaSanitizer;
                $canQuickCreate = $sanitizer->buildQuickCreateSchema($table, $config, $quickCreate, $aiConfig, $request)->fields !== [];
            }
        }

        $canSummarize = PolicyResolver::authorizeAi($aiConfig, 'summarize', $table, $config, $request);

        $canInvestigate = PolicyResolver::authorizeAi($aiConfig, 'outlier_investigation', $table, $config, $request);

        $canApprovalTriage = PolicyResolver::authorizeAi($aiConfig, 'approval_triage', $table, $config, $request);

        $canDiagnose = PolicyResolver::authorizeAi($aiConfig, 'diagnostics', $table, $config, $request);

        $canWhatIf = PolicyResolver::authorizeAi($aiConfig, 'what_if_simulation', $table, $config, $request);

        $allowed = [
            'conditional_formatting' => $canFormatting,
            'query' => $canQuery,
            'action' => $canAction,
            'batch_edits' => $canBatchEdits,
            'formula' => $canFormula,
            'saved_view' => $canSavedView,
            'quick_create' => $canQuickCreate,
            'summarize' => $canSummarize,
            'investigate' => $canInvestigate,
            'approval_triage' => $canApprovalTriage,
            'diagnose' => $canDiagnose,
            'what_if' => $canWhatIf,
        ];

        $result = [];

        foreach (self::CATALOG as $token) {
            if ($allowed[$token] ?? false) {
                $result[$token] = [
                    'key' => $token,
                    'hint' => mb_substr(self::HINTS[$token], 0, AiIntentRouteRequest::MAX_HINT_LENGTH),
                ];
            }
        }

        return $result;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{response: AiIntentRouteDriverResponse, usage: ?AiTokenUsage}
     */
    private function invokeRouterDriver(
        AbstractTable $table,
        AiConfig $aiConfig,
        Request $request,
        string $driverName,
        TableAiRouterDriver $driver,
        AiIntentRouteRequest $routeRequest,
    ): array {
        $actorId = $this->resolveActorId($request);
        $model = $this->resolveDriverModel($driverName);

        $reservation = $this->budgetEnforcer?->reserveOrFail(
            table: $table,
            aiConfig: $aiConfig,
            request: $request,
            capability: 'intent_routing',
            driverName: $driverName,
            model: $model,
            actorId: $actorId,
            requestPayload: $routeRequest,
        );

        $reconciled = false;

        try {
            $this->enforceDailyLimit($table, $aiConfig, $driverName, $actorId);
            $response = $driver->routeIntent($routeRequest);

            $effectiveUsage = $reservation !== null && $this->budgetEnforcer !== null
                ? $this->budgetEnforcer->reconcile(
                    active: $reservation,
                    driverUsage: $response->usage,
                    inputPayload: $routeRequest,
                    outputPayload: $response,
                    actualModel: $response->model,
                )
                : $response->usage;

            $reconciled = true;

            return [
                'response' => $response,
                'usage' => $effectiveUsage,
            ];
        } finally {
            if (! $reconciled && $reservation !== null && $this->budgetEnforcer !== null) {
                $this->budgetEnforcer->release($reservation);
            }
        }
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function enforceDailyLimit(
        AbstractTable $table,
        AiConfig $aiConfig,
        string $driverName,
        string $actorId,
    ): void {
        $limit = $aiConfig->getDailyLimit();

        if ($limit === null || $limit <= 0) {
            return;
        }

        $container = Container::getInstance();

        if (! $container->bound(RateLimiter::class)) {
            return;
        }

        /** @var RateLimiter $limiter */
        $limiter = $container->make(RateLimiter::class);
        $rateKey = "tabula:ai:daily:{$table->name()}:{$actorId}";

        if ($limiter->tooManyAttempts($rateKey, $limit)) {
            $retryAfter = max(1, (int) $limiter->availableIn($rateKey));

            throw AiRateLimitException::exceeded(
                retryAfter: $retryAfter,
                provider: $driverName,
                model: $this->resolveDriverModel($driverName),
                reason: 'rate_limited',
                message: "AI daily quota exceeded for '{$driverName}'. Please retry in {$retryAfter}s.",
            );
        }

        $limiter->hit($rateKey, 86400);
    }

    /**
     * @param  array<string, array{key: string, hint: string}>  $capabilities
     * @return array{
     *     invalid: bool,
     *     capabilities: list<string>,
     *     alternatives: list<string>,
     *     excluded: list<array{capability: string, reason: string}>,
     *     confidence: float,
     *     reason: string,
     * }
     */
    private function sanitize(
        AiIntentRouteDriverResponse $raw,
        array $capabilities,
        int $maxCapabilities,
    ): array {
        if (AiQueryProposalValidator::hasPrototypePollutionKeys($raw->capabilities)
            || AiQueryProposalValidator::hasPrototypePollutionKeys($raw->alternatives)
        ) {
            return [
                'invalid' => true,
                'capabilities' => [],
                'alternatives' => [],
                'excluded' => [],
                'confidence' => 0.0,
                'reason' => '',
            ];
        }

        $selected = [];
        $seenSelected = [];
        $excluded = [];
        $seenExcluded = [];
        $primaryConfidence = null;
        $primaryReason = '';

        foreach ($raw->capabilities as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $token = $entry['capability'] ?? null;

            if (! is_string($token) || $token === '') {
                continue;
            }

            if (! isset($capabilities[$token])) {
                $this->recordExcludedToken($token, $excluded, $seenExcluded);

                continue;
            }

            if (isset($seenSelected[$token])) {
                continue;
            }

            if (count($selected) >= $maxCapabilities) {
                continue;
            }

            $seenSelected[$token] = true;
            $selected[] = $token;

            if ($primaryConfidence === null) {
                $rawConf = $entry['confidence'] ?? null;
                $primaryConfidence = is_numeric($rawConf)
                    ? max(0.0, min(1.0, (float) $rawConf))
                    : 0.5;

                if (is_string($entry['reason'] ?? null)) {
                    $primaryReason = $entry['reason'];
                }
            }
        }

        $alternatives = [];
        $seenAlt = [];

        foreach ($raw->alternatives as $altToken) {
            if (! is_string($altToken) || $altToken === '') {
                continue;
            }

            if (! isset($capabilities[$altToken])) {
                $this->recordExcludedToken($altToken, $excluded, $seenExcluded);

                continue;
            }

            if (isset($seenSelected[$altToken]) || isset($seenAlt[$altToken])) {
                continue;
            }

            $seenAlt[$altToken] = true;
            $alternatives[] = $altToken;
        }

        $rawReason = $raw->reason !== '' ? $raw->reason : $primaryReason;
        $cleanReason = $this->sanitizeReason($rawReason);

        return [
            'invalid' => false,
            'capabilities' => $selected,
            'alternatives' => $alternatives,
            'excluded' => $excluded,
            'confidence' => $primaryConfidence ?? 0.5,
            'reason' => $cleanReason,
        ];
    }

    /**
     * @param  list<array{capability: string, reason: string}>  $excluded
     * @param  array<string, true>  $seenExcluded
     */
    private function recordExcludedToken(string $rawToken, array &$excluded, array &$seenExcluded): void
    {
        $truncated = mb_substr($rawToken, 0, 64);

        if (preg_match('/^[a-z_]{1,64}$/', $truncated) !== 1 || isset($seenExcluded[$truncated])) {
            return;
        }

        $seenExcluded[$truncated] = true;
        $excluded[] = [
            'capability' => $truncated,
            'reason' => 'not_available',
        ];
    }

    private function sanitizeReason(string $reason): string
    {
        $stripped = preg_replace('/[\x00-\x1F\x7F]+/', '', $reason);
        $clean = trim(is_string($stripped) ? $stripped : $reason);

        return mb_substr($clean, 0, 200);
    }

    /**
     * @return list<string>
     */
    private function extractHistory(mixed $rawHistory, int $maxPromptLength): array
    {
        if (! is_array($rawHistory) || $rawHistory === []) {
            return [];
        }

        $prompts = [];

        foreach ($rawHistory as $turn) {
            $rawPrompt = is_array($turn) ? ($turn['prompt'] ?? null) : (is_string($turn) ? $turn : null);

            if (! is_string($rawPrompt)) {
                continue;
            }

            $stripped = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawPrompt);
            $clean = trim(is_string($stripped) ? $stripped : $rawPrompt);

            if ($clean === '') {
                continue;
            }

            $prompts[] = mb_substr($clean, 0, max(20, $maxPromptLength));
        }

        if (count($prompts) > AiIntentRouteRequest::MAX_HISTORY_TURNS) {
            return array_slice($prompts, -AiIntentRouteRequest::MAX_HISTORY_TURNS);
        }

        return $prompts;
    }

    private function resolveActionCatalogBuilder(): AiActionCatalogBuilder
    {
        if ($this->actionCatalogBuilder !== null) {
            return $this->actionCatalogBuilder;
        }

        $container = Container::getInstance();

        return $container->bound(AiActionCatalogBuilder::class)
            ? $container->make(AiActionCatalogBuilder::class)
            : new AiActionCatalogBuilder;
    }

    private function resolveActorId(Request $request): string
    {
        if ($this->actorResolver !== null) {
            return $this->actorResolver->resolve($request);
        }

        $container = Container::getInstance();

        if ($container->bound(ActorResolver::class)) {
            return $container->make(ActorResolver::class)->resolve($request);
        }

        return (new ActorResolver)->resolve($request);
    }

    private function resolveDriverModel(string $driverName): ?string
    {
        if ($driverName === 'gemini') {
            $model = trim(ContainerConfig::string('tabula.ai.drivers.gemini.model', 'gemini-3.5-flash-lite'));

            return $model !== '' ? $model : 'gemini-3.5-flash-lite';
        }

        $configured = ContainerConfig::nullableString("tabula.ai.drivers.{$driverName}.model");

        return $configured !== null && trim($configured) !== '' ? trim($configured) : null;
    }
}
