<?php

declare(strict_types=1);

namespace Tabula\Alerts;

use Carbon\CarbonImmutable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionFunction;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Automations\AlertDeliveryPayload;
use Tabula\Automations\DeliveryChannelManager;
use Tabula\Automations\OwnerAuthorizationGuard;
use Tabula\Columns\Column;
use Tabula\Columns\ComputedColumn;
use Tabula\Columns\FormulaColumn;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Contracts\AlertStore;
use Tabula\Contracts\DataSource;
use Tabula\Contracts\PolicyAwareDeliveryChannel;
use Tabula\DataSources\CollectionDataSource;
use Tabula\DataSources\QueryBuilderDataSource;
use Tabula\Enums\AutomationStatus;
use Tabula\Enums\FxFallbackBehavior;
use Tabula\Enums\FxRateMode;
use Tabula\Events\TableAlertAutoPaused;
use Tabula\Events\TableAlertEvaluated;
use Tabula\Events\TableAlertFailed;
use Tabula\Events\TableAlertResolved;
use Tabula\Events\TableAlertTriggered;
use Tabula\Exceptions\FxRateUnavailableException;
use Tabula\Exports\ExportRunner;
use Tabula\Filters\Filter;
use Tabula\Fx\FxExecutionContext;
use Tabula\Fx\FxManager;
use Tabula\Fx\FxSqlCompiler;
use Tabula\Query\SqlQueryHelpers;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Query\TableQueryContext;
use Tabula\Query\TableQueryEngine;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Security\TableGuardrails;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\Views\SavedViewData;
use Throwable;

/**
 * Evaluates alert metrics against Eloquent and custom DataSource queries and runs cooldown/state-change deduplication.
 */
final class AlertEvaluator
{
    public function __construct(
        private readonly AlertManager $alertManager,
        private readonly DeliveryChannelManager $channelManager,
        private readonly TableQueryEngine $engine,
        private readonly TableRequestValidator $validator,
    ) {}

    /**
     * Execute a read-only dry-run evaluation for POST {uri}/set test_alert without DB writes or delivery.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     ok: true,
     *     metric: string,
     *     current_value: int|float|null,
     *     formatted_value: string|null,
     *     would_trigger: bool,
     *     requires_baseline: bool,
     * }
     */
    public function testCondition(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        AlertConfig $alertConfig,
        AlertMetric $metric,
        AlertCondition $condition,
    ): array {
        $currentValue = $this->evaluateMetricValue($table, $config, $state, $request, $metric, $alertConfig);
        $evaluation = $condition->evaluate($currentValue, previousValue: null);

        return [
            'ok' => true,
            'metric' => $metric->key,
            'current_value' => $currentValue,
            'formatted_value' => $metric->formatValue($currentValue),
            'would_trigger' => $evaluation['triggered'],
            'requires_baseline' => $evaluation['requires_baseline'],
        ];
    }

    /**
     * Evaluate a persisted TableAlertRecord end-to-end with runtime owner re-auth, deduplication, and delivery.
     */
    public function evaluateRecord(TableAlertRecord $record, ?CarbonImmutable $now = null): void
    {
        $evaluatedAt = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $executionContext = $record->toExecutionContext($evaluatedAt);
        $store = $this->alertManager->driver();
        $table = null;

        try {
            ['table' => $table, 'request' => $request, 'config' => $config] = $executionContext->rehydrate();

            $auth = OwnerAuthorizationGuard::authorizeAlert($record, $table, $config, $request, $executionContext);

            if (! $auth['authorized'] || $auth['owner'] === null || $auth['alert_config'] === null) {
                $reason = $auth['reason'] ?? 'alert_unauthorized';
                $store->markPaused($record->id, AutomationStatus::PausedUnauthorized->value, $reason, $evaluatedAt);
                $this->recordAuditRun($store, $record, 'paused_unauthorized', null, $record->lastValue, $reason, $evaluatedAt, $record->nextRunAt ?? $evaluatedAt);
                $this->dispatchEvent(new TableAlertAutoPaused(
                    tableClass: $table::class,
                    tableName: $table->name(),
                    alertId: $record->id,
                    reason: $reason,
                    ownerId: $record->ownerId,
                    tenantScope: $record->tenantScope,
                ));

                return;
            }

            $owner = $auth['owner'];
            $alertConfig = $auth['alert_config'];
            $metric = $alertConfig->findMetric($record->condition->metric, $table, $config, $request);

            if ($metric === null) {
                throw new InvalidArgumentException("Alert metric [{$record->condition->metric}] is no longer available on table [{$table->name()}].");
            }

            $builder = TableBuilder::resolve($table, $config, $request);
            $visibleColumns = array_values(array_filter($builder->columns(), static fn (Column $c): bool => $c->isVisible($request)));
            $visibleFilters = array_values(array_filter($builder->filters(), static fn (Filter $f): bool => $f->isVisible($request)));
            $sanitizedState = SavedViewData::sanitizeState($record->state, $config, $visibleColumns, $visibleFilters, $table, $request, $builder);
            $sanitizedState['now'] = $evaluatedAt->toIso8601ZuluString();
            $sanitizedState['timezone'] = $record->timezone;
            $state = $this->validator->validateQueryStateArray($table, $config, $sanitizedState, $request);

            $currentValue = $this->evaluateMetricValue($table, $config, $state, $request, $metric, $alertConfig);
            $previousValue = $record->lastValue;
            $eval = $record->condition->evaluate($currentValue, $previousValue);
            $nextRunAt = $record->cadence->computeNextRunAt($evaluatedAt, $record->timezone);

            $wasInAlertState = $record->isInAlertState;
            $newInAlertState = $wasInAlertState;
            $newLastTriggeredAt = $record->lastTriggeredAt;

            if ($eval['requires_baseline']) {
                $outcome = 'baseline';
                $newInAlertState = false;
            } elseif ($eval['triggered']) {
                if ($record->condition->onlyOnStateChange && $wasInAlertState) {
                    $outcome = 'suppressed_unchanged';
                    $newInAlertState = true;
                } elseif (
                    $record->lastTriggeredAt !== null
                    && $evaluatedAt->lt($record->lastTriggeredAt->addMinutes($record->condition->cooldownMinutes))
                ) {
                    $outcome = 'suppressed_cooldown';
                    $newInAlertState = $wasInAlertState;
                } else {
                    $recipientCount = $this->deliverNotification(
                        $record,
                        $metric,
                        $table,
                        $owner,
                        $request,
                        $alertConfig,
                        $currentValue,
                        $previousValue,
                        isRecovery: false,
                        evaluatedAt: $evaluatedAt,
                    );

                    $newLastTriggeredAt = $evaluatedAt;
                    $newInAlertState = true;
                    $outcome = 'triggered';

                    $this->dispatchEvent(new TableAlertTriggered(
                        tableClass: $table::class,
                        tableName: $table->name(),
                        alertId: $record->id,
                        metricKey: $metric->key,
                        value: $currentValue,
                        threshold: $record->condition->threshold,
                        channel: $record->channel,
                        recipientCount: $recipientCount,
                    ));
                }
            } else {
                if ($wasInAlertState && $record->condition->notifyOnRecovery) {
                    $this->deliverNotification(
                        $record,
                        $metric,
                        $table,
                        $owner,
                        $request,
                        $alertConfig,
                        $currentValue,
                        $previousValue,
                        isRecovery: true,
                        evaluatedAt: $evaluatedAt,
                    );

                    $newInAlertState = false;
                    $outcome = 'resolved';

                    $this->dispatchEvent(new TableAlertResolved(
                        tableClass: $table::class,
                        tableName: $table->name(),
                        alertId: $record->id,
                        metricKey: $metric->key,
                        value: $currentValue,
                        threshold: $record->condition->threshold,
                    ));
                } else {
                    $newInAlertState = false;
                    $outcome = 'ok';
                }
            }

            $updatedAlert = $record->withEvaluationState(
                isInAlertState: $newInAlertState,
                lastValue: $currentValue,
                lastEvaluatedAt: $evaluatedAt,
                lastTriggeredAt: $newLastTriggeredAt,
                nextRunAt: $nextRunAt,
                consecutiveFailures: 0,
            );

            $run = new AlertRunRecord(
                id: (string) Str::ulid(),
                alertId: $record->id,
                tableName: $record->tableName,
                tenantScope: $record->tenantScope,
                outcome: $outcome,
                value: $currentValue,
                previousValue: $previousValue,
                error: null,
                evaluatedAt: $evaluatedAt,
            );

            $store->recordEvaluation($updatedAlert, $run, $nextRunAt);

            $this->dispatchEvent(new TableAlertEvaluated(
                tableClass: $table::class,
                tableName: $table->name(),
                alertId: $record->id,
                metricKey: $metric->key,
                value: $currentValue,
                previousValue: $previousValue,
                outcome: $outcome,
            ));
        } catch (Throwable $e) {
            $failures = $record->consecutiveFailures + 1;
            $maxFailures = ContainerConfig::int('tabula.automations.max_consecutive_failures', 5, 1);
            $nextRunAt = $record->cadence->computeNextRunAt($evaluatedAt, $record->timezone);

            $failedAlert = $record->withEvaluationState(
                isInAlertState: $record->isInAlertState,
                lastValue: $record->lastValue,
                lastEvaluatedAt: $evaluatedAt,
                lastTriggeredAt: $record->lastTriggeredAt,
                nextRunAt: $nextRunAt,
                consecutiveFailures: $failures,
            );

            $failedRun = new AlertRunRecord(
                id: (string) Str::ulid(),
                alertId: $record->id,
                tableName: $record->tableName,
                tenantScope: $record->tenantScope,
                outcome: 'failed',
                value: null,
                previousValue: $record->lastValue,
                error: $e->getMessage(),
                evaluatedAt: $evaluatedAt,
            );

            $store->recordEvaluation($failedAlert, $failedRun, $nextRunAt);

            $tableClass = $table instanceof AbstractTable ? $table::class : $record->tableClass;
            $tableName = $table instanceof AbstractTable ? $table->name() : $record->tableName;

            if ($failures >= $maxFailures) {
                $store->markPaused($record->id, AutomationStatus::PausedFailed->value, 'max_consecutive_failures', $evaluatedAt);
                $this->dispatchEvent(new TableAlertAutoPaused(
                    tableClass: $tableClass,
                    tableName: $tableName,
                    alertId: $record->id,
                    reason: 'max_consecutive_failures',
                    ownerId: $record->ownerId,
                    tenantScope: $record->tenantScope,
                ));
            }

            $this->dispatchEvent(new TableAlertFailed(
                tableClass: $tableClass,
                tableName: $tableName,
                alertId: $record->id,
                error: $e->getMessage(),
            ));

            throw $e;
        } finally {
            $executionContext->finalizeTenancy();
        }
    }

    /**
     * Evaluate a single allowlisted AlertMetric read-only against Eloquent or custom DataSource.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public function evaluateMetricValue(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        AlertMetric $metric,
        ?AlertConfig $alertConfig = null,
    ): int|float|null {
        $builder = TableBuilder::resolve($table, $config, $request);
        $queryContext = ExportRunner::buildQueryContext($table, $config, $state, $request, $builder);
        $alertContext = new TableQueryContext(
            table: $queryContext->table,
            config: $queryContext->config,
            state: $queryContext->state,
            request: $queryContext->request,
            visibleColumns: $queryContext->visibleColumns,
            visibleFilters: $queryContext->visibleFilters,
            endpoint: 'alert',
        );

        if ($metric->aggregate === 'custom' && $metric->customResolver !== null) {
            return $this->invokeCustomResolver($metric->customResolver, $table, $config, $state, $request, $alertContext);
        }

        $customDataSource = $table->dataSource();
        $fxContext = $this->resolveMetricFxContext($table, $config, $state, $request, $alertContext, $metric, $customDataSource);

        if ($customDataSource !== null) {
            if ($fxContext !== null && $fxContext->active && $customDataSource instanceof CollectionDataSource) {
                $colObj = $this->findMetricColumn($alertContext->visibleColumns, $metric);

                if ($colObj !== null) {
                    $rows = $customDataSource->resolveScopedCollectionExcludingFilter($alertContext);
                    $agg = $metric->aggregate === 'average' ? 'avg' : strtolower($metric->aggregate);
                    $res = $customDataSource->summarizeCollectionColumnsWithFx($rows, [$colObj], $alertContext, $fxContext, $agg);
                    $fxVal = $res[$colObj->getKey()] ?? null;

                    if (is_array($fxVal) || $fxContext->hasMissingRates() && $fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative) {
                        throw new FxRateUnavailableException(
                            missingPairs: $fxContext->getMissingPairs(),
                            reportingCurrency: $fxContext->reportingCurrency,
                        );
                    }

                    return SqlSummaryCompiler::normalizeNumeric($fxVal);
                }
            }

            if ($fxContext !== null && $fxContext->active && $customDataSource instanceof QueryBuilderDataSource) {
                if ($fxContext->fallbackBehavior === FxFallbackBehavior::KeepNative && $fxContext->hasMissingRates()) {
                    throw new FxRateUnavailableException(
                        missingPairs: $fxContext->getMissingPairs(),
                        reportingCurrency: $fxContext->reportingCurrency,
                    );
                }

                $colObj = $this->findMetricColumn($alertContext->visibleColumns, $metric);
                $comp = $colObj?->getComponent();
                $currCol = ($comp instanceof MoneyCell ? $comp->getCurrencyColumn() : null) ?? $fxContext->fxColumn;
                $targetKey = $colObj?->getKey() ?? ($metric->column ?? '*');
                $spec = [
                    'column' => $targetKey,
                    'aggregate' => $metric->aggregate,
                ];

                if ($colObj === null && $currCol !== null) {
                    $spec['currency_column'] = $currCol;
                }

                $results = $customDataSource->summarize($alertContext, [$metric->key => $spec], $fxContext);
                $rawResult = $results[$metric->key] ?? null;

                if (is_array($rawResult)) {
                    throw new FxRateUnavailableException(
                        missingPairs: $fxContext->getMissingPairs(),
                        reportingCurrency: $fxContext->reportingCurrency,
                    );
                }

                return SqlSummaryCompiler::normalizeNumeric($rawResult);
            }

            $summaryDef = [
                $metric->key => [
                    'column' => $metric->column ?? '*',
                    'aggregate' => $metric->aggregate,
                ],
            ];
            $results = $customDataSource->summarize($alertContext, $summaryDef);

            if (array_key_exists($metric->key, $results)) {
                return SqlSummaryCompiler::normalizeNumeric($results[$metric->key]);
            }

            if ($metric->aggregate === 'count' && ($metric->column === null || $metric->column === '*')) {
                return ExportRunner::countDataSourceRows($customDataSource, $config, $alertContext, 'filtered', [], []);
            }

            return null;
        }

        $query = $this->engine->buildScopedQuery($alertContext, forListing: false);
        $maxMs = $alertConfig?->getMaxExecutionMs()
            ?? $config->resolveGuardrails()->getMaxExecutionMs()
            ?? ContainerConfig::int('tabula.alerts.max_execution_ms', 5000, 1);

        $guardrails = TableGuardrails::make()->maxExecutionMs($maxMs);

        return $guardrails->runWithTimeout(
            $query->getConnection(),
            function () use ($query, $metric, $alertContext, $fxContext): int|float|null {
                if ($metric->aggregate === 'count' && ($metric->column === null || $metric->column === '*')) {
                    $base = SqlQueryHelpers::stripOrderingAndSelects($query);

                    return (int) $base->getCountForPagination();
                }

                $columnsByKey = [];

                foreach ($alertContext->visibleColumns as $col) {
                    $columnsByKey[$col->getKey()] = $col;
                }

                $activeFx = $fxContext;

                if ($activeFx !== null && $activeFx->active) {
                    $colObj = $this->findMetricColumn($alertContext->visibleColumns, $metric);
                    $comp = $colObj?->getComponent();
                    $currCol = ($comp instanceof MoneyCell ? $comp->getCurrencyColumn() : null) ?? $activeFx->fxColumn;

                    if ($activeFx->fallbackBehavior === FxFallbackBehavior::KeepNative && $activeFx->hasMissingRates()) {
                        throw new FxRateUnavailableException(
                            missingPairs: $activeFx->getMissingPairs(),
                            reportingCurrency: $activeFx->reportingCurrency,
                        );
                    }

                    $targetKey = $colObj?->getKey() ?? ($metric->column ?? '*');
                    $spec = [
                        'column' => $targetKey,
                        'aggregate' => $metric->aggregate,
                    ];

                    if ($colObj === null && $currCol !== null) {
                        $spec['currency_column'] = $currCol;
                    }

                    $results = SqlSummaryCompiler::executeDataSourceSummaries(
                        $query,
                        [$metric->key => $spec],
                        'tabula_alert_',
                        $columnsByKey,
                        $activeFx,
                    );

                    $rawResult = $results[$metric->key] ?? null;

                    if (is_array($rawResult)) {
                        throw new FxRateUnavailableException(
                            missingPairs: $activeFx->getMissingPairs(),
                            reportingCurrency: $activeFx->reportingCurrency,
                        );
                    }

                    return SqlSummaryCompiler::normalizeNumeric($rawResult);
                }

                $results = SqlSummaryCompiler::executeDataSourceSummaries($query, [
                    $metric->key => [
                        'column' => $metric->column ?? '*',
                        'aggregate' => $metric->aggregate,
                    ],
                ], 'tabula_alert_', $columnsByKey);

                return SqlSummaryCompiler::normalizeNumeric($results[$metric->key] ?? null);
            },
            $table::class,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  DataSource<mixed>|null  $customDataSource
     */
    private function resolveMetricFxContext(
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        TableQueryContext $alertContext,
        AlertMetric $metric,
        ?DataSource $customDataSource,
    ): ?FxExecutionContext {
        $fxConfig = $config->getFxConfig();

        if ($fxConfig === null || ! $fxConfig->isAuthorized($request)) {
            return null;
        }

        if (strtolower($metric->aggregate) === 'count' || $metric->column === null || $metric->column === '*') {
            return null;
        }

        $activeCurrency = $state->currency ?? $fxConfig->getReportingCurrency();

        if ($activeCurrency === null || $activeCurrency === '' || strtolower($activeCurrency) === 'native') {
            return null;
        }

        $colObj = $this->findMetricColumn($alertContext->visibleColumns, $metric);
        $comp = $colObj?->getComponent();
        $metricFormatType = strtolower((string) ($metric->getFormat()['type'] ?? ''));
        $isMoney = $comp instanceof MoneyCell || $metricFormatType === 'money';

        if (! $isMoney) {
            return null;
        }

        $currencyCol = ($comp instanceof MoneyCell ? $comp->getCurrencyColumn() : null) ?? $fxConfig->getFxColumn();
        $fixedCurrency = ($comp instanceof MoneyCell && $comp->getCurrencyColumn() === null) ? $comp->getCurrency() : null;

        $container = Container::getInstance();
        $fxManager = $container->bound(FxManager::class)
            ? $container->make(FxManager::class)
            : new FxManager;
        $provider = $fxManager->resolveForTable($config, $request);

        if ($customDataSource instanceof CollectionDataSource) {
            $rows = $customDataSource->resolveScopedCollectionExcludingFilter($alertContext);

            return $this->engine->resolveFxContextFromCollection(
                $rows,
                $fxConfig,
                $provider,
                $activeCurrency,
                $currencyCol !== null ? [$currencyCol] : [],
                $fixedCurrency !== null ? [$fixedCurrency] : [],
                $alertContext,
            );
        }

        if ($customDataSource instanceof QueryBuilderDataSource) {
            $query = $customDataSource->buildScopedQueryForComparison($alertContext);
        } elseif ($customDataSource !== null) {
            return null;
        } else {
            $query = $this->engine->buildScopedQuery($alertContext, forListing: false);
        }

        $currencies = $fixedCurrency !== null ? [$fixedCurrency] : [];
        $datedPairs = [];
        $dateCol = $fxConfig->getDateColumn();

        if ($currencyCol !== null) {
            if ($fxConfig->getRateMode() === FxRateMode::TransactionDate && $dateCol !== null) {
                $maxPairs = ContainerConfig::int('tabula.fx.max_distinct_rate_pairs', 500, 1);
                $discovered = FxSqlCompiler::discoverDistinctCurrencyDatePairs($query, $currencyCol, $dateCol, $maxPairs);
                $datedPairs = $discovered['pairs'];

                if ($discovered['truncated'] && $fxConfig->getFallbackBehavior() === FxFallbackBehavior::Fail) {
                    throw FxRateUnavailableException::pairLimitExceeded($maxPairs + 1, $maxPairs, strtoupper(trim($activeCurrency)));
                }
            } else {
                $maxCurrencies = ContainerConfig::int('tabula.fx.max_distinct_currencies', 200, 1);
                $discovered = FxSqlCompiler::discoverDistinctCurrencies($query, $currencyCol, $maxCurrencies);
                $currencies = array_merge($currencies, $discovered['currencies']);
            }
        }

        $fxContext = FxExecutionContext::resolveBatch($provider, $fxConfig, $activeCurrency, $currencies, $datedPairs);

        $hasAmountTarget = $colObj !== null || ($metric->column !== null && $metric->column !== '');

        if ($currencyCol !== null && $hasAmountTarget && $fxContext->active) {
            if (! FxSqlCompiler::shouldUseChunkedFallback($fxContext, count($fxContext->datedMultipliers()))) {
                if ($colObj instanceof FormulaColumn) {
                    $colObj->activateRequest($alertContext->request);
                    $compiledAmount = $colObj->compileForQuery($query);
                } elseif ($colObj instanceof ComputedColumn && ! $colObj->hasJsonPath() && ! ($query instanceof EloquentBuilder && $colObj->getSelectRaw() !== null)) {
                    $compiledAmount = null;
                } else {
                    $compiledAmount = SqlSummaryCompiler::resolveTargetSqlCompiled($query, $colObj, $metric->column);
                }

                if ($compiledAmount !== null) {
                    $missingCheck = FxSqlCompiler::compileUnconvertibleCountExpression(
                        $query,
                        $compiledAmount,
                        $currencyCol,
                        $fxContext,
                        $dateCol,
                    );
                    $base = SqlQueryHelpers::stripOrderingAndSelects($query);
                    $row = $base->selectRaw("({$missingCheck->sql}) AS tabula_fx_unconv", $missingCheck->bindings)->first();
                    $unconv = (int) ($row->tabula_fx_unconv ?? 0);

                    if ($unconv > 0 && ! $fxContext->hasMissingRates()) {
                        $fxContext->recordMissingPair('UNKNOWN', $fxContext->reportingCurrency);
                        $fxContext->recordUnconvertible($unconv);
                        $fxContext->assertNoMissingRatesIfFailMode();
                    } elseif ($unconv > 0) {
                        $fxContext->recordUnconvertible($unconv);
                    }
                }
            }
        }

        return $fxContext;
    }

    /**
     * @param  list<Column<mixed>>  $visibleColumns
     * @return Column<mixed>|null
     */
    private function findMetricColumn(array $visibleColumns, AlertMetric $metric): ?Column
    {
        foreach ($visibleColumns as $col) {
            if ($col->getKey() === $metric->column || $col->getAttribute() === $metric->column) {
                return $col;
            }
        }

        return null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function invokeCustomResolver(
        \Closure $resolver,
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        TableQueryContext $context,
    ): int|float|null {
        $ref = new ReflectionFunction($resolver);
        $params = $ref->getParameters();

        if ($params === []) {
            return SqlSummaryCompiler::normalizeNumeric($resolver());
        }

        $firstType = $params[0]->getType();

        if ($firstType instanceof ReflectionNamedType && $firstType->getName() === TableQueryContext::class) {
            return SqlSummaryCompiler::normalizeNumeric($resolver($context));
        }

        return SqlSummaryCompiler::normalizeNumeric($resolver($table, $config, $state, $request));
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function deliverNotification(
        TableAlertRecord $record,
        AlertMetric $metric,
        AbstractTable $table,
        Authenticatable $owner,
        Request $request,
        AlertConfig $alertConfig,
        int|float|null $currentValue,
        int|float|null $previousValue,
        bool $isRecovery,
        CarbonImmutable $evaluatedAt,
    ): int {
        if (! in_array($record->channel, $alertConfig->getChannels(), true)) {
            throw new InvalidArgumentException("Delivery channel [{$record->channel}] is no longer enabled for alerts on table [{$table->name()}].");
        }

        $driver = $this->channelManager->driver($record->channel);

        if (! $driver->supportsAlerts()) {
            throw new InvalidArgumentException("Delivery channel [{$record->channel}] does not support alerts.");
        }

        $policy = $alertConfig->toRecipientPolicy($record->tenantScope);
        $payload = new AlertDeliveryPayload(
            alert: $record,
            metric: $metric,
            table: $table,
            owner: $owner,
            request: $request,
            policy: $policy,
            tenantScope: $record->tenantScope,
            currentValue: $currentValue,
            previousValue: $previousValue,
            formattedValue: $metric->formatValue($currentValue),
            isRecovery: $isRecovery,
            evaluatedAt: $evaluatedAt,
        );

        $driver->deliverAlert($payload);

        if ($driver instanceof PolicyAwareDeliveryChannel) {
            return $driver->countResolvedTargets($record->recipients, $owner, $request, $policy);
        }

        return max(1, count($record->recipients));
    }

    private function recordAuditRun(
        AlertStore $store,
        TableAlertRecord $record,
        string $outcome,
        int|float|null $value,
        int|float|null $previousValue,
        ?string $error,
        CarbonImmutable $evaluatedAt,
        CarbonImmutable $nextRunAt,
    ): void {
        $run = new AlertRunRecord(
            id: (string) Str::ulid(),
            alertId: $record->id,
            tableName: $record->tableName,
            tenantScope: $record->tenantScope,
            outcome: $outcome,
            value: $value,
            previousValue: $previousValue,
            error: $error,
            evaluatedAt: $evaluatedAt,
        );
        $store->recordEvaluation(
            $record->withEvaluationState(
                isInAlertState: $record->isInAlertState,
                lastValue: $record->lastValue,
                lastEvaluatedAt: $evaluatedAt,
                lastTriggeredAt: $record->lastTriggeredAt,
                nextRunAt: $nextRunAt,
                consecutiveFailures: $record->consecutiveFailures,
            ),
            $run,
            $nextRunAt,
        );
    }

    private function dispatchEvent(object $event): void
    {
        $container = Container::getInstance();

        if ($container->bound('events')) {
            $container->make('events')->dispatch($event);
        }
    }
}
