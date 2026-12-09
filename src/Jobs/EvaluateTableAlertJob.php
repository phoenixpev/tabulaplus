<?php

declare(strict_types=1);

namespace Tabula\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Request;
use Illuminate\Queue\InteractsWithQueue;
use Tabula\AbstractTable;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\AlertEvaluator;
use Tabula\Alerts\AlertManager;
use Tabula\Alerts\TableAlert;
use Tabula\Query\TableExecutionContext;
use Tabula\Query\TableQueryState;
use Tabula\Query\TableRequestValidator;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Tabula\TabulaManager;

/**
 * Queued job evaluating a persisted TableAlertRecord or code-defined TableAlert with tenant rehydration and teardown.
 */
final class EvaluateTableAlertJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly ?string $alertRecordId = null,
        public readonly ?TableExecutionContext $executionContext = null,
        public readonly ?string $evaluatedAtIso = null,
        public readonly ?string $alertKey = null,
    ) {}

    public function handle(
        AlertManager $alertManager,
        AlertEvaluator $evaluator,
        TableRequestValidator $validator,
    ): void {
        $now = is_string($this->evaluatedAtIso) && $this->evaluatedAtIso !== ''
            ? CarbonImmutable::parse($this->evaluatedAtIso)->utc()
            : CarbonImmutable::now('UTC');

        if ($this->alertRecordId !== null && $this->alertRecordId !== '') {
            $record = $alertManager->driver()->findById($this->alertRecordId);

            if ($record === null || ! $record->isEnabled) {
                return;
            }

            $evaluator->evaluateRecord($record, $now);

            return;
        }

        if ($this->alertKey === null || $this->alertKey === '') {
            return;
        }

        $alert = $this->resolveCodeAlert($this->alertKey);

        if ($alert === null) {
            return;
        }

        $ctx = $this->executionContext ?? $alert->getExecutionContext();

        if ($ctx !== null) {
            try {
                ['table' => $table, 'request' => $request, 'state' => $state, 'config' => $config] = $ctx->rehydrate();
                $this->evaluateCodeAlert($alert, $table, $config, $state, $request, $evaluator);
            } finally {
                $ctx->finalizeTenancy();
            }

            return;
        }

        $container = Container::getInstance();
        /** @var AbstractTable<mixed> $table */
        $table = $container->make($alert->getTableClass());
        $config = $table->resolveConfig();
        $rawState = $alert->getState();

        if ($rawState instanceof TableQueryState) {
            $state = $rawState;
            $request = Request::create('/');
        } else {
            $request = Request::create('/', 'GET', $rawState);
            $state = $validator->validateQueryStateArray($table, $config, $rawState, $request);
        }

        $this->evaluateCodeAlert($alert, $table, $config, $state, $request, $evaluator);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function evaluateCodeAlert(
        TableAlert $alert,
        AbstractTable $table,
        TableConfig $config,
        TableQueryState $state,
        Request $request,
        AlertEvaluator $evaluator,
    ): void {
        $metric = $alert->getMetric();
        $condition = $alert->getCondition();
        $value = $evaluator->evaluateMetricValue($table, $config, $state, $request, $metric, $table->alerts() instanceof AlertConfig ? $table->alerts() : null);

        if ($condition->isMet($value) && $alert->getTriggeredCallback() !== null) {
            ($alert->getTriggeredCallback())($value, $alert);
        }
    }

    private function resolveCodeAlert(string $key): ?TableAlert
    {
        $container = Container::getInstance();

        if ($container->bound(TabulaManager::class)) {
            /** @var TabulaManager $tabula */
            $tabula = $container->make(TabulaManager::class);
            $registered = $tabula->registeredAlerts();

            if (isset($registered[$key])) {
                return $registered[$key];
            }
        }

        foreach (ContainerConfig::array('tabula.alerts.definitions') as $entry) {
            if (is_callable($entry)) {
                $entry = $entry();
            }

            if ($entry instanceof TableAlert && $entry->getKey() === $key) {
                return $entry;
            }

            if (is_array($entry) && (string) ($entry['key'] ?? '') === $key) {
                return TableAlert::fromArray($entry);
            }
        }

        return null;
    }
}
