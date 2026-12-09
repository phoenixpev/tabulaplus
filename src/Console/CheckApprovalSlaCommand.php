<?php

declare(strict_types=1);

namespace Tabula\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Approvals\ApprovalChain;
use Tabula\Approvals\ApprovalEngine;
use Tabula\Approvals\ApprovalManager;
use Tabula\Approvals\ApprovalRequestData;
use Tabula\Approvals\ApprovalStatus;
use Tabula\Approvals\Stores\DatabaseApprovalStore;
use Tabula\Approvals\Stores\JsonColumnApprovalStore;
use Tabula\Components\Cells\ApprovalStatusCell;
use Tabula\Events\ApprovalStageOverdue;
use Tabula\Filters\ApprovalFilter;
use Tabula\Support\ContainerConfig;
use Tabula\Support\JsonPathSql;
use Tabula\TableBuilder;
use Throwable;

/**
 * Scans overdue pending approval stages, dispatches ApprovalStageOverdue, and invokes stage onOverdue escalation hooks at most once per stage attempt.
 */
final class CheckApprovalSlaCommand extends Command
{
    protected $signature = 'tabula:approvals:check-sla
                            {--chain= : Restrict check to a single approval chain key}
                            {--table=* : Concrete AbstractTable classes to inspect for chains}
                            {--path=* : Directories to scan for AbstractTable subclasses}';

    protected $description = 'Detect overdue multi-stage approval stages and trigger SLA escalation events/callbacks once per stage attempt.';

    public function handle(
        ApprovalManager $approvals,
        ApprovalEngine $engine,
        TableDiscoverer $discoverer,
    ): int {
        $chainFilter = is_string($this->option('chain')) && $this->option('chain') !== ''
            ? $this->option('chain')
            : null;

        /** @var array<string, ApprovalChain> $chains */
        $chains = $engine->registeredChains();

        /** @var array<string, list<class-string<Model>>> $jsonStoreModels */
        $jsonStoreModels = [];

        $tableClasses = $this->resolveTableClasses($discoverer);
        $probeRequest = Request::create('/');

        foreach ($tableClasses as $tableClass) {
            try {
                /** @var AbstractTable<mixed> $table */
                $table = $this->laravel->make($tableClass);
                $config = $table->resolveConfig();
                $builder = TableBuilder::resolveForDiagnostics($table, $config, $probeRequest);
                $modelClass = $table->dataSource() === null ? $table->query()->getModel()::class : null;
            } catch (Throwable) {
                continue;
            }

            foreach ($this->extractChainsFromBuilder($builder) as $chain) {
                $chains[$chain->getKey()] = $chain;

                if ($modelClass !== null && $approvals->resolveForChain($chain) instanceof JsonColumnApprovalStore) {
                    $jsonStoreModels[$chain->getKey()][] = $modelClass;
                }
            }
        }

        $now = CarbonImmutable::now('UTC');
        $escalated = 0;

        $store = $approvals->driver('database');

        if ($store instanceof DatabaseApprovalStore && $store->tableExists()) {
            $escalated += $store->processUnnotifiedOverdue(
                now: $now,
                chainKey: $chainFilter,
                callback: function (ApprovalRequestData $req) use ($chains, $now): void {
                    $subjectModel = $this->loadSubjectModel($req);
                    $this->triggerOverdue($req, $subjectModel, $chains[$req->chainKey] ?? null, $now);
                },
            );
        }

        foreach ($chains as $chainKey => $chain) {
            if ($chainFilter !== null && $chainKey !== $chainFilter) {
                continue;
            }

            $chainStore = $approvals->resolveForChain($chain);

            if (! $chainStore instanceof JsonColumnApprovalStore) {
                continue;
            }

            $col = $chainStore->getColumn();
            $nowZulu = $now->toIso8601ZuluString();

            foreach (array_unique($jsonStoreModels[$chainKey] ?? []) as $modelClass) {
                $query = $modelClass::query();
                $dueExpr = JsonPathSql::expression($query, "{$col}->stage_due_at");
                $notifiedExpr = JsonPathSql::expression($query, "{$col}->overdue_notified_at");

                $query->whereNotNull($query->getModel()->qualifyColumn($col))
                    ->where(JsonPathSql::expression($query, "{$col}->chain_key"), '=', $chainKey)
                    ->where(JsonPathSql::expression($query, "{$col}->status"), '=', ApprovalStatus::Pending->value)
                    ->whereNotNull($dueExpr)
                    ->where($dueExpr, '<=', $nowZulu)
                    ->whereNull($notifiedExpr)
                    ->chunkById(100, function ($models) use ($chainStore, $chain, $now, &$escalated): void {
                        foreach ($models as $model) {
                            $tenantScope = $this->extractJsonTenantScope($model, $chainStore->getColumn());
                            $claimed = $chainStore->claimOverdueNotification($chain, $model, $tenantScope, $now);

                            if ($claimed !== null) {
                                $this->triggerOverdue($claimed, $model, $chain, $now);
                                $escalated++;
                            }
                        }
                    });
            }
        }

        $this->info("Checked approval SLAs: {$escalated} overdue stage escalation(s) triggered.");

        return self::SUCCESS;
    }

    private function triggerOverdue(
        ApprovalRequestData $req,
        ?Model $model,
        ?ApprovalChain $chain,
        CarbonImmutable $now,
    ): void {
        $overdueSeconds = $req->overdueSeconds($now);

        if (ContainerConfig::bool('tabula.observability.events', true)) {
            event(new ApprovalStageOverdue(
                approvalRequest: $req,
                model: $model,
                overdueSeconds: $overdueSeconds,
            ));
        }

        if ($chain !== null && $req->currentStageKey !== null) {
            $stage = $chain->getStage($req->currentStageKey);
            $callback = $stage?->getOnOverdueCallback();

            if ($callback !== null) {
                $callback($req, $model);
            }
        }
    }

    private function loadSubjectModel(ApprovalRequestData $req): ?Model
    {
        $class = Relation::getMorphedModel($req->subjectType) ?? $req->subjectType;

        if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        return $class::query()->whereKey($req->subjectId)->first();
    }

    private function extractJsonTenantScope(Model $model, string $column): ?string
    {
        $raw = $model->getAttribute($column);

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($raw)) {
            return null;
        }

        $scope = $raw['tenant_scope'] ?? null;

        return is_string($scope) && $scope !== '' ? $scope : null;
    }

    /**
     * @return list<class-string<AbstractTable>>
     */
    private function resolveTableClasses(TableDiscoverer $discoverer): array
    {
        $explicit = $this->option('table');
        $classes = [];

        if (is_array($explicit) && $explicit !== []) {
            foreach ($explicit as $entry) {
                if (is_string($entry) && class_exists($entry) && is_subclass_of($entry, AbstractTable::class)) {
                    $classes[] = $entry;
                }
            }
        }

        $pathsOpt = $this->option('path');
        $paths = is_array($pathsOpt) && $pathsOpt !== []
            ? array_values(array_map('strval', $pathsOpt))
            : null;

        return array_values(array_unique(array_merge($classes, $discoverer->discover($paths))));
    }

    /**
     * @return list<ApprovalChain>
     */
    private function extractChainsFromBuilder(TableBuilder $builder): array
    {
        $chains = [];

        foreach ($builder->columns() as $col) {
            $component = $col->getComponent();

            if ($component instanceof ApprovalStatusCell && $component->getChain() !== null) {
                $chain = $component->getChain();
                $chains[$chain->getKey()] = $chain;
            }
        }

        foreach ($builder->filters() as $filter) {
            if ($filter instanceof ApprovalFilter && $filter->getChain() !== null) {
                $chain = $filter->getChain();
                $chains[$chain->getKey()] = $chain;
            }
        }

        $actions = ActionGroup::flatten(array_merge(
            $builder->rowActions(),
            $builder->bulkActions(),
        ));

        foreach ($actions as $action) {
            if ($action instanceof Action && $action->getChain() !== null) {
                $chain = $action->getChain();
                $chains[$chain->getKey()] = $chain;
            }
        }

        return array_values($chains);
    }
}
