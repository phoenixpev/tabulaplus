<?php

declare(strict_types=1);

namespace Tabula\Ai;

use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Actions\BulkEditAction;
use Tabula\Ai\DTO\AiActionCatalog;
use Tabula\Ai\DTO\AiActionDescriptor;
use Tabula\Security\PolicyResolver;
use Tabula\TableBuilder;
use Tabula\TableConfig;

/**
 * Builds actor-authorized, double-opt-in AI action catalogs strictly classified by builder list membership.
 */
final class AiActionCatalogBuilder
{
    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function build(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): AiActionCatalog {
        if ($table->dataSource() !== null) {
            return new AiActionCatalog([], hash('sha256', 'empty'));
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $descriptors = [];

        $canRow = $aiConfig->allowsActions()
            && PolicyResolver::authorizeAi($aiConfig, 'actions', $table, $config, $request);
        $canBulk = $aiConfig->allowsBulkActions()
            && PolicyResolver::authorizeAi($aiConfig, 'bulk_actions', $table, $config, $request);

        if ($canRow) {
            foreach ($this->flattenCallableActions($builder->rowActions(), $table, $config, $request) as $action) {
                $descriptors[] = $this->describeAction($action, 'row', $table, $aiConfig, $request);
            }
        }

        if ($canBulk) {
            foreach ($this->flattenCallableActions($builder->bulkActions(), $table, $config, $request) as $action) {
                $descriptors[] = $this->describeAction($action, 'bulk', $table, $aiConfig, $request);
            }
        }

        $catalogHash = hash(
            'sha256',
            json_encode(array_map(static fn (AiActionDescriptor $d): array => $d->toArray(), $descriptors), JSON_THROW_ON_ERROR),
        );

        return new AiActionCatalog($descriptors, $catalogHash);
    }

    /**
     * Fast capability check used when building schemas and endpoint maps without serializing all field schemas.
     *
     * @param  AbstractTable<mixed>  $table
     * @param  'row'|'bulk'  $scope
     */
    public function hasAnyCallableAction(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        string $scope,
    ): bool {
        if ($table->dataSource() !== null) {
            return false;
        }

        $capability = $scope === 'row' ? 'actions' : 'bulk_actions';

        if (! PolicyResolver::authorizeAi($aiConfig, $capability, $table, $config, $request)) {
            return false;
        }

        $builder = TableBuilder::resolve($table, $config, $request);
        $items = $scope === 'row' ? $builder->rowActions() : $builder->bulkActions();

        return $this->flattenCallableActions($items, $table, $config, $request, stopAfterFirst: true) !== [];
    }

    /**
     * Resolve live Action instance strictly within the specified builder list ('row' or 'bulk').
     *
     * @param  AbstractTable<mixed>  $table
     * @param  'row'|'bulk'  $scope
     */
    public function findCallableAction(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $actionKey,
        string $scope,
    ): ?Action {
        $builder = TableBuilder::resolve($table, $config, $request);
        $items = $scope === 'row' ? $builder->rowActions() : $builder->bulkActions();

        foreach ($this->flattenCallableActions($items, $table, $config, $request) as $action) {
            if ($action->getKey() === $actionKey) {
                return $action;
            }
        }

        return null;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     * @param  AbstractTable<mixed>  $table
     * @return list<Action<mixed>>
     */
    private function flattenCallableActions(
        array $items,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        bool $stopAfterFirst = false,
    ): array {
        $found = [];

        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                if (! $item->isAuthorized($request)) {
                    continue;
                }

                foreach ($item->getActions() as $child) {
                    if ($this->isEligibleForCatalog($child, $table, $config, $request)) {
                        $found[] = $child;

                        if ($stopAfterFirst) {
                            return $found;
                        }
                    }
                }

                continue;
            }

            if ($item instanceof Action && $this->isEligibleForCatalog($item, $table, $config, $request)) {
                $found[] = $item;

                if ($stopAfterFirst) {
                    return $found;
                }
            }
        }

        return $found;
    }

    /**
     * @param  Action<mixed>  $action
     * @param  AbstractTable<mixed>  $table
     */
    private function isEligibleForCatalog(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if (! $action->isAiCallable()) {
            return false;
        }

        return PolicyResolver::authorizeAction($action, $table, $config, $request, null);
    }

    /**
     * @param  Action<mixed>  $action
     * @param  'row'|'bulk'  $scope
     * @param  AbstractTable<mixed>  $table
     */
    private function describeAction(
        Action $action,
        string $scope,
        AbstractTable $table,
        AiConfig $aiConfig,
        Request $request,
    ): AiActionDescriptor {
        $fields = $action->resolveFieldsForTable($table, $request);

        return new AiActionDescriptor(
            key: $action->getKey(),
            scope: $scope,
            label: $action->getLabel(null, $request),
            description: $action->getAiDescription(),
            examples: $action->getAiExamples(),
            variant: $action->getVariant()->value,
            isBulkEdit: $action instanceof BulkEditAction,
            fields: $fields,
            maxRecords: $action->getMaxRecords(),
            hasCohortConstraint: $action->hasCohortConstraint(),
            requiresDangerAck: $action->requiresAiDangerConfirm($aiConfig),
            dangerConfirmPhrase: $action->getAiDangerConfirmPhrase(),
        );
    }
}
