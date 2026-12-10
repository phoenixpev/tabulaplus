<?php

declare(strict_types=1);

namespace Tabula\Ai\Evals;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Tabula\AbstractTable;
use Tabula\Ai\AiChartCapabilityGate;
use Tabula\Ai\AiConfig;
use Tabula\Ai\AiModelTierResolver;
use Tabula\Ai\Drivers\ArrayFakeAiDriver;
use Tabula\Ai\DTO\AiTokenUsage;
use Tabula\Ai\TableAiService;
use Tabula\Console\TableDiscoverer;
use Tabula\Events\TableAiProposalGenerated;
use Tabula\Events\TableAiQueryExecuted;
use Tabula\Events\TableAiSchemaFallbackTriggered;
use Tabula\Exceptions\AiDriverUnavailableException;
use Tabula\Exceptions\AiProposalException;
use Tabula\Exceptions\AiRateLimitException;
use Tabula\Exceptions\AiTokenBudgetExceededException;
use Tabula\Security\PolicyResolver;
use Tabula\Support\AiErrorSanitizer;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Throwable;
use WeakMap;

/**
 * Executes golden prompt eval datasets through the real TableAiService pipeline in deterministic or live mode.
 */
final class AiEvalRunner
{
    /** @var WeakMap<Dispatcher, object{target: ?self}>|null */
    private static ?WeakMap $dispatcherHooks = null;

    /**
     * @var array{
     *     generated: ?TableAiProposalGenerated,
     *     fallback: bool,
     *     executed: ?TableAiQueryExecuted
     * }|null
     */
    private ?array $activeCapture = null;

    public function __construct(
        private readonly TableAiService $aiService,
        private readonly TableDiscoverer $discoverer,
        private readonly AiModelTierResolver $modelTierResolver = new AiModelTierResolver,
    ) {}

    /**
     * @param  list<string>  $tables
     * @param  list<string>  $capabilities
     * @return list<AiEvalCase>
     */
    public function filterCases(
        AiEvalDataset $dataset,
        array $tables = [],
        array $capabilities = [],
    ): array {
        return $dataset->filter($tables, $capabilities);
    }

    /**
     * Validate telemetry redaction, global and per-table model tiering configuration.
     *
     * @param  list<string>  $tables
     * @param  list<string>  $capabilities
     *
     * @throws InvalidArgumentException
     */
    public function validateConfiguration(
        AiEvalDataset $dataset,
        array $tables = [],
        array $capabilities = [],
    ): void {
        if (ContainerConfig::get('tabula.ai.telemetry.redact_prompts', true) !== true) {
            throw new InvalidArgumentException('tabula.ai.telemetry.redact_prompts must remain true.');
        }

        $this->modelTierResolver->validateGlobalConfiguration();

        $container = Container::getInstance();

        foreach ($this->filterCases($dataset, $tables, $capabilities) as $case) {
            $tableClass = $this->discoverer->resolveClass($case->table);

            if ($tableClass === null) {
                continue;
            }

            /** @var AbstractTable<mixed> $table */
            $table = $container->make($tableClass);
            $aiConfig = $table->resolveConfig()->getAiConfig();

            if ($aiConfig instanceof AiConfig) {
                $this->modelTierResolver->validateTableConfiguration($aiConfig);
            }
        }
    }

    /**
     * Validate dataset cases against discovered tables and canonical capabilities without invoking any driver.
     *
     * @param  list<string>  $tables
     * @param  list<string>  $capabilities
     * @return list<AiEvalCase>
     */
    public function validateCases(
        AiEvalDataset $dataset,
        array $tables = [],
        array $capabilities = [],
    ): array {
        $this->validateConfiguration($dataset, $tables, $capabilities);

        $filtered = $this->filterCases($dataset, $tables, $capabilities);

        foreach ($filtered as $case) {
            if (! in_array($case->capability, AiEvalDataset::CANONICAL_CAPABILITIES, true)) {
                throw new InvalidArgumentException("Unknown AI capability [{$case->capability}] in eval case [{$case->id}].");
            }

            if ($this->discoverer->resolveClass($case->table) === null) {
                throw new InvalidArgumentException("Unknown table [{$case->table}] in eval case [{$case->id}].");
            }
        }

        return $filtered;
    }

    /**
     * @return array<string, mixed>
     */
    public static function isolatedConfigOverrides(): array
    {
        return [
            'tabula.ai.cache_ttl_seconds' => 0,
            'tabula.ai.summary_cache_ttl_seconds' => 0,
            'tabula.ai.quick_create_cache_ttl_seconds' => 0,
            'tabula.ai.saved_view_cache_ttl_seconds' => 0,
            'tabula.ai.diagnostics_cache_ttl_seconds' => 0,
            'tabula.ai.outlier_cache_ttl_seconds' => 0,
            'tabula.ai.what_if_cache_ttl_seconds' => 0,
            'tabula.ai.approval_triage.cache_ttl_seconds' => 0,
            'tabula.ai.token_budgets.enabled' => false,
            'tabula.ai.daily_limit' => null,
            'tabula.ai.telemetry.enabled' => true,
            'tabula.ai.telemetry.feedback' => false,
            'tabula.observability.events' => true,
        ];
    }

    /**
     * @param  list<string>  $tables
     * @param  list<string>  $capabilities
     */
    public function run(
        AiEvalDataset $dataset,
        bool $live = false,
        array $tables = [],
        array $capabilities = [],
        ?string $driverOverride = null,
    ): AiEvalReport {
        $this->validateConfiguration($dataset, $tables, $capabilities);

        $filtered = $this->filterCases($dataset, $tables, $capabilities);
        $container = Container::getInstance();
        $configRepo = ContainerConfig::config();
        $overrides = self::isolatedConfigOverrides();
        $snapshotKeys = array_merge(array_keys($overrides), ['tabula.ai.driver']);
        $savedConfig = [];

        if ($configRepo !== null) {
            foreach ($snapshotKeys as $key) {
                $savedConfig[$key] = $configRepo->get($key);
            }
        }

        $previousDriver = $savedConfig['tabula.ai.driver'] ?? null;
        $normalizedDriverOverride = is_string($driverOverride) && trim($driverOverride) !== ''
            ? strtolower(trim($driverOverride))
            : null;

        if ($configRepo !== null) {
            foreach ($overrides as $key => $value) {
                $configRepo->set($key, $value);
            }

            if ($normalizedDriverOverride !== null) {
                $configRepo->set('tabula.ai.driver', $normalizedDriverOverride);
            }
        }

        $tabulaManager = $container->bound(TabulaManager::class)
            ? $container->make(TabulaManager::class)
            : null;
        $hadFakeExtension = $tabulaManager !== null && array_key_exists('fake', $tabulaManager->aiDriverExtensions());
        $previousFakeExtension = $hadFakeExtension ? $tabulaManager->aiDriverExtensions()['fake'] : null;

        $dispatcher = $container->bound('events') ? $container->make('events') : null;
        $hookSlot = $dispatcher instanceof Dispatcher ? $this->attachCaptureHook($dispatcher) : null;

        $caseResults = [];
        $capabilityBuckets = [];
        $durations = [];
        $fallbackCount = 0;
        $promptTokens = 0;
        $completionTokens = 0;
        $totalTokens = 0;
        $estimatedCostUsd = null;
        $passedCount = 0;
        $failedCount = 0;
        $erroredCount = 0;

        try {
            foreach ($filtered as $case) {
                $result = $this->runSingleCase($case, $live, $container, $hookSlot, $normalizedDriverOverride);
                $caseResults[] = $result;
                $durations[] = $result['duration_ms'];

                if ($result['schema_fallback']) {
                    $fallbackCount++;
                }

                $promptTokens += $result['prompt_tokens'];
                $completionTokens += $result['completion_tokens'];
                $totalTokens += $result['total_tokens'];

                if ($result['estimated_cost_usd'] !== null) {
                    $estimatedCostUsd = ($estimatedCostUsd ?? 0.0) + $result['estimated_cost_usd'];
                }

                if ($result['errored']) {
                    $erroredCount++;
                } elseif ($result['passed']) {
                    $passedCount++;
                } else {
                    $failedCount++;
                }

                $cap = $result['capability'];
                $capabilityBuckets[$cap] ??= ['cases' => 0, 'passed' => 0];
                $capabilityBuckets[$cap]['cases']++;

                if ($result['passed']) {
                    $capabilityBuckets[$cap]['passed']++;
                }
            }
        } finally {
            if ($hookSlot !== null) {
                $hookSlot->target = null;
            }

            $this->activeCapture = null;

            if (! $live && $tabulaManager !== null) {
                if ($previousFakeExtension !== null) {
                    $tabulaManager->extendAiDriver('fake', $previousFakeExtension);
                } else {
                    $tabulaManager->forgetAiDriverExtension('fake');
                }
            }

            if ($configRepo !== null) {
                foreach ($savedConfig as $key => $value) {
                    $configRepo->set($key, $value);
                }
            }
        }

        $total = count($caseResults);
        $accuracy = $total > 0 ? round($passedCount / $total, 4) : 0.0;
        $fallbackRate = $total > 0 ? round($fallbackCount / $total, 4) : 0.0;

        sort($durations, SORT_NUMERIC);
        $p50 = $this->percentile($durations, 0.50);
        $p95 = $this->percentile($durations, 0.95);
        $max = $durations === [] ? 0.0 : (float) max($durations);

        $capabilitiesSummary = [];

        foreach ($capabilityBuckets as $cap => $stats) {
            $capabilitiesSummary[$cap] = [
                'cases' => $stats['cases'],
                'passed' => $stats['passed'],
                'accuracy' => $stats['cases'] > 0 ? round($stats['passed'] / $stats['cases'], 4) : 0.0,
            ];
        }

        $effectiveDriver = $live
            ? ($normalizedDriverOverride ?? (is_string($previousDriver) && trim($previousDriver) !== '' ? strtolower(trim($previousDriver)) : 'null'))
            : 'fake';

        return new AiEvalReport(
            cases: $caseResults,
            capabilities: $capabilitiesSummary,
            casesTotal: $total,
            casesPassed: $passedCount,
            casesFailed: $failedCount,
            casesErrored: $erroredCount,
            accuracy: $accuracy,
            schemaFallbackCount: $fallbackCount,
            schemaFallbackRate: $fallbackRate,
            p50LatencyMs: round($p50, 3),
            p95LatencyMs: round($p95, 3),
            maxLatencyMs: round($max, 3),
            promptTokens: $promptTokens,
            completionTokens: $completionTokens,
            totalTokens: $totalTokens,
            estimatedCostUsd: $estimatedCostUsd !== null ? round($estimatedCostUsd, 6) : null,
            thresholds: [
                'min_accuracy' => null,
                'max_schema_fallback_rate' => null,
                'max_p95_latency_ms' => null,
                'max_total_tokens' => null,
            ],
            regressions: [],
            hasErroredCases: $erroredCount > 0,
            dataset: $dataset->name,
            mode: $live ? 'live' : 'deterministic',
            driver: $effectiveDriver,
            generatedAt: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
        );
    }

    /**
     * @param  object{target: ?self}|null  $hookSlot
     * @return array{
     *     id: string,
     *     table: string,
     *     capability: string,
     *     status: string,
     *     passed: bool,
     *     errored: bool,
     *     duration_ms: float,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     total_tokens: int,
     *     estimated_cost_usd: float|null,
     *     schema_fallback: bool,
     *     dropped_fields: list<string>,
     *     failures: list<string>
     * }
     */
    private function runSingleCase(
        AiEvalCase $case,
        bool $live,
        Container $container,
        ?object $hookSlot,
        ?string $driverOverride = null,
    ): array {
        $startHr = hrtime(true);

        if (! in_array($case->capability, AiEvalDataset::CANONICAL_CAPABILITIES, true)) {
            return $this->errorCaseResult($case, $startHr, "Unknown AI capability [{$case->capability}].");
        }

        $tableClass = $this->discoverer->resolveClass($case->table);

        if ($tableClass === null) {
            return $this->errorCaseResult($case, $startHr, "Unknown table [{$case->table}].");
        }

        /** @var AbstractTable<mixed> $table */
        $table = $container->make($tableClass);
        $config = $table->resolveConfig();
        $aiConfig = $config->getAiConfig();

        if (! $aiConfig instanceof AiConfig) {
            return $this->errorCaseResult($case, $startHr, "Table [{$case->table}] does not have AI configured.");
        }

        $request = Request::create('/');

        if ($container->bound('auth')) {
            $request->setUserResolver(static fn (?string $guard = null): mixed => $container->make('auth')->guard($guard)->user());
        }

        if (! PolicyResolver::authorizeTable($table, $config, $request)
            || ! $this->authorizeEvalCapability($aiConfig, $case->capability, $table, $config, $request)
        ) {
            return $this->errorCaseResult($case, $startHr, "unauthorized: table or AI capability [{$case->capability}] denied.");
        }

        $effectiveConfig = $config;
        $effectiveAiConfig = $aiConfig;

        if (! $live) {
            $tabulaManager = $container->bound(TabulaManager::class)
                ? $container->make(TabulaManager::class)
                : new TabulaManager($container);
            $fake = $tabulaManager->fakeAi();
            $fake->reset();
            $this->applyFakeResponse($fake, $case);

            $effectiveAiConfig = (clone $aiConfig)->driver('fake');
            $effectiveConfig = (clone $config)->ai($effectiveAiConfig);
        } elseif ($driverOverride !== null) {
            $effectiveAiConfig = (clone $aiConfig)->driver($driverOverride);
            $effectiveConfig = (clone $config)->ai($effectiveAiConfig);
        }

        $this->activeCapture = [
            'generated' => null,
            'fallback' => false,
            'executed' => null,
        ];

        if ($hookSlot !== null) {
            $hookSlot->target = $this;
        }

        $payload = [];
        $actualStatus = 'ok';
        $actualCapability = $case->capability;
        /** @var list<string> $droppedFields */
        $droppedFields = [];
        $usage = null;
        $errored = false;
        $errorFailures = [];

        try {
            $result = $this->invokeCapability($table, $effectiveConfig, $effectiveAiConfig, $request, $case);
            $payload = $this->extractPayload($result);
            $usage = $this->extractUsage($result);

            if (is_object($result) && property_exists($result, 'droppedFields') && is_array($result->droppedFields)) {
                $droppedFields = array_values(array_map('strval', $result->droppedFields));
            }
        } catch (AiProposalException $e) {
            $actualStatus = $e->errorCode === 'ai_proposal_empty' ? 'empty' : 'error';
            $droppedFields = array_values(array_map('strval', $e->droppedFields));

            if (($case->expect['status'] ?? 'ok') !== $actualStatus) {
                $errorFailures[] = "exception ({$e->errorCode}): ".AiErrorSanitizer::scrubSecrets($e->getMessage());

                if ($e->errorCode === 'ai_driver_error' || $e->httpStatus >= 500) {
                    $errored = true;
                }
            }
        } catch (AiDriverUnavailableException $e) {
            $actualStatus = 'error';
            $errored = true;
            $errorFailures[] = 'driver_unavailable: '.AiErrorSanitizer::scrubSecrets($e->getMessage());
        } catch (AiRateLimitException $e) {
            $actualStatus = 'rate_limited';
            $errored = ($case->expect['status'] ?? 'ok') !== 'rate_limited';

            if ($errored) {
                $errorFailures[] = 'rate_limited: '.AiErrorSanitizer::scrubSecrets($e->getMessage());
            }
        } catch (AiTokenBudgetExceededException $e) {
            $actualStatus = 'budget_exceeded';
            $errored = ($case->expect['status'] ?? 'ok') !== 'budget_exceeded';

            if ($errored) {
                $errorFailures[] = 'budget_exceeded: '.AiErrorSanitizer::scrubSecrets($e->getMessage());
            }
        } catch (Throwable $e) {
            $actualStatus = 'error';
            $errored = true;
            $errorFailures[] = 'error: '.(AiErrorSanitizer::sanitizeDetail($e->getMessage(), 300) ?? $e::class);
        } finally {
            $capture = $this->activeCapture;
            $this->activeCapture = null;

            if ($hookSlot !== null) {
                $hookSlot->target = null;
            }
        }

        $executed = $capture['executed'] ?? null;
        $generated = $capture['generated'] ?? null;
        $schemaFallback = ($capture['fallback'] ?? false) || ($generated?->schemaFallback === true);

        if ($executed instanceof TableAiQueryExecuted) {
            $actualStatus = $executed->status;
            $actualCapability = $executed->capability;
            $droppedFields = $executed->droppedFields;
            $usage ??= $executed->usage;
        }

        if ($generated instanceof TableAiProposalGenerated) {
            $usage = $generated->usage ?? $usage;
        }

        $durationMs = $generated?->durationMs
            ?? $executed?->durationMs
            ?? round((hrtime(true) - $startHr) / 1_000_000, 3);

        $failures = $errorFailures;

        if (! $errored) {
            $failures = array_merge(
                $failures,
                $this->evaluateExpectations(
                    expect: $case->expect,
                    payload: $payload,
                    actualStatus: $actualStatus,
                    actualCapability: $actualCapability,
                    droppedFields: $droppedFields,
                    durationMs: $durationMs,
                ),
            );
        }

        $passed = ! $errored && $failures === [];

        return [
            'id' => $case->id,
            'table' => $case->table,
            'capability' => $case->capability,
            'status' => $actualStatus,
            'passed' => $passed,
            'errored' => $errored,
            'duration_ms' => round($durationMs, 3),
            'prompt_tokens' => $usage?->inputTokens ?? 0,
            'completion_tokens' => $usage?->outputTokens ?? 0,
            'total_tokens' => $usage?->totalTokens ?? 0,
            'estimated_cost_usd' => $usage?->estimatedCostUsd,
            'schema_fallback' => $schemaFallback,
            'dropped_fields' => $droppedFields,
            'failures' => array_values(array_unique($failures)),
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     table: string,
     *     capability: string,
     *     status: string,
     *     passed: bool,
     *     errored: bool,
     *     duration_ms: float,
     *     prompt_tokens: int,
     *     completion_tokens: int,
     *     total_tokens: int,
     *     estimated_cost_usd: float|null,
     *     schema_fallback: bool,
     *     dropped_fields: list<string>,
     *     failures: list<string>
     * }
     */
    private function errorCaseResult(AiEvalCase $case, int $startHr, string $message): array
    {
        return [
            'id' => $case->id,
            'table' => $case->table,
            'capability' => $case->capability,
            'status' => 'error',
            'passed' => false,
            'errored' => true,
            'duration_ms' => round((hrtime(true) - $startHr) / 1_000_000, 3),
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => 0,
            'estimated_cost_usd' => null,
            'schema_fallback' => false,
            'dropped_fields' => [],
            'failures' => [$message],
        ];
    }

    private function applyFakeResponse(ArrayFakeAiDriver $fake, AiEvalCase $case): void
    {
        $response = $case->fake['response'] ?? null;

        if (! is_array($response)) {
            return;
        }

        match ($case->capability) {
            'query', 'pin_rows', 'compare_rows', 'row_drill_down', 'chart_composer' => $fake->respondWithQuery($response),
            'summarize' => $fake->respondWithSummary($response),
            'import_assist' => $fake->respondWithImportAssist($response),
            'action_propose' => $fake->fakeActionResponse($response),
            'batch_edits' => $fake->respondWithBatchEdits($response),
            'conditional_formatting' => $fake->respondWithFormatting($response),
            'formula_columns' => $fake->respondWithFormula($response),
            'saved_views' => $fake->respondWithSavedView($response),
            'quick_create' => $fake->respondWithQuickCreate($response),
            'outlier_investigation' => $fake->respondWithOutlierInvestigation($response),
            'what_if_simulation' => $fake->respondWithWhatIfSimulation($response),
            'approval_triage' => $fake->respondWithApprovalTriage($response),
            'diagnostics' => $fake->respondWithDiagnostics($response),
            default => null,
        };
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function authorizeEvalCapability(
        AiConfig $aiConfig,
        string $capability,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if ($capability === 'action_propose') {
            return ($aiConfig->allowsActions() && PolicyResolver::authorizeAi($aiConfig, 'actions', $table, $config, $request))
                || ($aiConfig->allowsBulkActions() && PolicyResolver::authorizeAi($aiConfig, 'bulk_actions', $table, $config, $request));
        }

        if ($capability === 'chart_composer') {
            return AiChartCapabilityGate::isEnabled($table, $config, $aiConfig, $request);
        }

        return PolicyResolver::authorizeAi($aiConfig, $capability, $table, $config, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function invokeCapability(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        AiEvalCase $case,
    ): mixed {
        return match ($case->capability) {
            'query', 'pin_rows', 'compare_rows', 'row_drill_down', 'chart_composer' => $this->aiService->query(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $case->prompt,
            ),
            'summarize' => $this->aiService->summarize(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $case->prompt,
            ),
            'conditional_formatting' => $this->aiService->proposeFormattingRules(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $case->prompt,
            ),
            'formula_columns' => $this->aiService->authorFormula(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $case->prompt,
            ),
            'what_if_simulation' => $this->aiService->simulateWhatIf(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $case->prompt,
            ),
            'saved_views' => $this->aiService->proposeSavedView(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $case->prompt,
            ),
            'quick_create' => $this->aiService->quickCreatePrefill(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawSnippet: $case->prompt,
            ),
            'action_propose' => $this->aiService->proposeAction(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $case->prompt,
            ),
            'batch_edits' => $this->aiService->stageBatchEdits(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $case->prompt,
            ),
            'outlier_investigation' => $this->aiService->investigateOutliers(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $case->prompt,
            ),
            'approval_triage' => $this->aiService->triageApprovals(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                rawPrompt: $case->prompt,
            ),
            'diagnostics' => $this->aiService->diagnose(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                payload: ['prompt' => $case->prompt],
            ),
            'import_assist' => $this->aiService->importAssist(
                table: $table,
                config: $config,
                aiConfig: $aiConfig,
                request: $request,
                importToken: is_string($case->fake['import_token'] ?? null) ? $case->fake['import_token'] : '',
            ),
            default => throw new InvalidArgumentException("Unsupported AI eval capability [{$case->capability}]."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function extractPayload(mixed $result): array
    {
        if (is_array($result)) {
            return $result;
        }

        if (is_object($result) && method_exists($result, 'toArray')) {
            /** @var array<string, mixed> $arr */
            $arr = $result->toArray();

            return $arr;
        }

        return [];
    }

    private function extractUsage(mixed $result): ?AiTokenUsage
    {
        if (is_object($result) && property_exists($result, 'usage') && $result->usage instanceof AiTokenUsage) {
            return $result->usage;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $expect
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $droppedFields
     * @return list<string>
     */
    private function evaluateExpectations(
        array $expect,
        array $payload,
        string $actualStatus,
        string $actualCapability,
        array $droppedFields,
        float $durationMs,
    ): array {
        $failures = [];

        if (isset($expect['status']) && is_string($expect['status']) && $actualStatus !== $expect['status']) {
            $failures[] = "status: expected [{$expect['status']}], got [{$actualStatus}]";
        }

        if (isset($expect['capability']) && is_string($expect['capability']) && $actualCapability !== $expect['capability']) {
            $failures[] = "capability: expected [{$expect['capability']}], got [{$actualCapability}]";
        }

        if (array_key_exists('patch', $expect) && is_array($expect['patch'])) {
            $target = array_key_exists('patch', $payload) && is_array($payload['patch'])
                ? $payload['patch']
                : $payload;
            $strict = ($expect['strict'] ?? false) === true;

            if ($strict) {
                if ($target !== $expect['patch']) {
                    $failures[] = 'patch: exact match failed';
                }
            } elseif (! $this->matchesSubset($expect['patch'], $target)) {
                $failures[] = 'patch: subset match failed';
            }
        }

        if (isset($expect['must_include_keys']) && is_array($expect['must_include_keys'])) {
            foreach ($expect['must_include_keys'] as $dotPath) {
                if (! is_string($dotPath) || $dotPath === '') {
                    continue;
                }

                if (! Arr::has($payload, $dotPath)) {
                    $failures[] = "must_include_keys: {$dotPath}";
                }
            }
        }

        if (isset($expect['must_exclude_keys']) && is_array($expect['must_exclude_keys'])) {
            foreach ($expect['must_exclude_keys'] as $dotPath) {
                if (! is_string($dotPath) || $dotPath === '') {
                    continue;
                }

                if (Arr::has($payload, $dotPath)) {
                    $failures[] = "must_exclude_keys: {$dotPath}";
                }
            }
        }

        if (array_key_exists('dropped_fields', $expect) && is_array($expect['dropped_fields'])) {
            $expectedDropped = array_values(array_map('strval', $expect['dropped_fields']));

            if (array_values($droppedFields) !== $expectedDropped) {
                $failures[] = sprintf(
                    'dropped_fields: expected [%s], got [%s]',
                    implode(', ', $expectedDropped),
                    implode(', ', $droppedFields),
                );
            }
        }

        if (isset($expect['max_duration_ms']) && is_numeric($expect['max_duration_ms'])) {
            $ceiling = (float) $expect['max_duration_ms'];

            if ($durationMs > $ceiling) {
                $failures[] = sprintf('max_duration_ms: %.2fms exceeded ceiling %.2fms', $durationMs, $ceiling);
            }
        }

        return $failures;
    }

    /**
     * @param  array<mixed>  $expected
     * @param  array<mixed>  $actual
     */
    private function matchesSubset(array $expected, array $actual): bool
    {
        if (array_is_list($expected)) {
            if (! array_is_list($actual) || count($actual) < count($expected)) {
                return false;
            }

            foreach ($expected as $index => $expectedItem) {
                if (! array_key_exists($index, $actual)) {
                    return false;
                }

                $actualItem = $actual[$index];

                if (is_array($expectedItem)) {
                    if (! is_array($actualItem) || ! $this->matchesSubset($expectedItem, $actualItem)) {
                        return false;
                    }
                } elseif ($actualItem !== $expectedItem) {
                    return false;
                }
            }

            return true;
        }

        foreach ($expected as $key => $expectedValue) {
            if (! array_key_exists($key, $actual)) {
                return false;
            }

            $actualValue = $actual[$key];

            if (is_array($expectedValue)) {
                if (! is_array($actualValue) || ! $this->matchesSubset($expectedValue, $actualValue)) {
                    return false;
                }
            } elseif ($actualValue !== $expectedValue) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<float>  $sorted
     */
    private function percentile(array $sorted, float $percentile): float
    {
        $count = count($sorted);

        if ($count === 0) {
            return 0.0;
        }

        $index = max(0, min($count - 1, (int) ceil($percentile * $count) - 1));

        return (float) $sorted[$index];
    }

    /**
     * @return object{target: ?self}
     */
    private function attachCaptureHook(Dispatcher $dispatcher): object
    {
        self::$dispatcherHooks ??= new WeakMap;

        if (isset(self::$dispatcherHooks[$dispatcher])) {
            return self::$dispatcherHooks[$dispatcher];
        }

        $slot = new class
        {
            public ?AiEvalRunner $target = null;
        };

        self::$dispatcherHooks[$dispatcher] = $slot;

        $dispatcher->listen(TableAiProposalGenerated::class, static function (TableAiProposalGenerated $event) use ($slot): void {
            if ($slot->target !== null && $slot->target->activeCapture !== null) {
                $slot->target->activeCapture['generated'] = $event;

                if ($event->schemaFallback) {
                    $slot->target->activeCapture['fallback'] = true;
                }
            }
        });

        $dispatcher->listen(TableAiSchemaFallbackTriggered::class, static function () use ($slot): void {
            if ($slot->target !== null && $slot->target->activeCapture !== null) {
                $slot->target->activeCapture['fallback'] = true;
            }
        });

        $dispatcher->listen(TableAiQueryExecuted::class, static function (TableAiQueryExecuted $event) use ($slot): void {
            if ($slot->target !== null && $slot->target->activeCapture !== null) {
                $slot->target->activeCapture['executed'] = $event;
            }
        });

        return $slot;
    }
}
