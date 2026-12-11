<?php

declare(strict_types=1);

namespace Tabula\Routing;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Components\ExpandableRow;
use Tabula\Exceptions\InvalidRowKeyException;
use Tabula\Exceptions\InvalidScopeTokenException;
use Tabula\Security\PolicyResolver;
use Tabula\Security\RowKeyEncoderManager;
use Tabula\Security\UnauthorizedMessageResolver;
use Tabula\TableBuilder;

/**
 * Verifies tb_sc_... scope tokens, re-walks parent->child chains through scoped queries, and returns an authorized child table.
 */
final class ScopedTableResolver
{
    public function __construct(
        private readonly TableRouteRegistry $registry,
        private readonly RowKeyEncoderManager $rowKeyEncoders,
        private readonly SubTableScopeToken $scopeTokens,
    ) {}

    /**
     * Resolve and authorize the leaf child table encoded in a scoped request's {scope} route parameter.
     *
     * @return array{0: TableRouteDefinition, 1: AbstractTable<mixed>}
     */
    public function resolve(Request $request): array
    {
        [$definition, $rootTable] = $this->registry->resolveAuthorizedTable($request);

        $scopeToken = (string) $request->route('scope', '');
        $rootTableScope = $this->rowKeyEncoders->tableScope($rootTable);
        $rootRouteScope = $this->rowKeyEncoders->routeScope($rootTable);

        $chain = $this->scopeTokens->decode($scopeToken, $rootTableScope, $rootRouteScope);

        $currentTable = $rootTable;
        $totalLinks = count($chain);

        foreach ($chain as $idx => $link) {
            $prefixChain = array_slice($chain, 0, $idx + 1);
            $linkScopeToken = ($idx === $totalLinks - 1)
                ? $scopeToken
                : $this->scopeTokens->encode($prefixChain, $rootTableScope, $rootRouteScope);

            $currentTable = $this->resolveNextLink(
                currentTable: $currentTable,
                rootTable: $rootTable,
                definition: $definition,
                link: $link,
                linkScopeToken: $linkScopeToken,
                prefixChain: $prefixChain,
                request: $request,
            );

            if (! PolicyResolver::authorizeTable($currentTable, $currentTable->resolveConfig(), $request)) {
                throw UnauthorizedMessageResolver::exception($request, 'view nested table data');
            }
        }

        return [$definition, $currentTable];
    }

    /**
     * @param  AbstractTable<mixed>  $currentTable
     * @param  AbstractTable<mixed>  $rootTable
     * @param  array{type: 'sub_table'|'table_modal', key: string, row_key: string}  $link
     * @param  list<array{type: 'sub_table'|'table_modal', key: string, row_key: string}>  $prefixChain
     * @return AbstractTable<mixed>
     */
    private function resolveNextLink(
        AbstractTable $currentTable,
        AbstractTable $rootTable,
        TableRouteDefinition $definition,
        array $link,
        string $linkScopeToken,
        array $prefixChain,
        Request $request,
    ): AbstractTable {
        if ($link['type'] === 'sub_table') {
            return $this->resolveSubTableLink(
                $currentTable,
                $rootTable,
                $definition,
                $link['key'],
                $link['row_key'],
                $linkScopeToken,
                $prefixChain,
                $request,
            );
        }

        return $this->resolveTableModalLink(
            $currentTable,
            $rootTable,
            $definition,
            $link['key'],
            $link['row_key'],
            $linkScopeToken,
            $prefixChain,
            $request,
        );
    }

    /**
     * @param  AbstractTable<mixed>  $currentTable
     * @param  AbstractTable<mixed>  $rootTable
     * @param  list<array{type: 'sub_table'|'table_modal', key: string, row_key: string}>  $prefixChain
     * @return AbstractTable<mixed>
     */
    private function resolveSubTableLink(
        AbstractTable $currentTable,
        AbstractTable $rootTable,
        TableRouteDefinition $definition,
        string $subTableKey,
        string $encodedParentKey,
        string $linkScopeToken,
        array $prefixChain,
        Request $request,
    ): AbstractTable {
        $rowComponent = $currentTable->rowComponent();

        if (! $rowComponent instanceof ExpandableRow) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $currentConfig = $currentTable->resolveConfig();
        $parentModel = $this->loadScopedParentRow($currentTable, $encodedParentKey, $request);

        if (! PolicyResolver::authorizeExpandableRow($rowComponent, $currentTable, $currentConfig, $request, $parentModel)) {
            throw UnauthorizedMessageResolver::exception($request, 'view nested table data');
        }

        $detail = $rowComponent->buildDetail($parentModel, $request);
        $subDef = $detail->getSubTable($subTableKey);

        if ($subDef === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $childContext = $currentTable->context()
            ->withBoundParent($currentTable, $parentModel)
            ->withScope($linkScopeToken, $rootTable::class, $definition->routeNamePrefix, $prefixChain);

        /** @var AbstractTable<mixed> $subTable */
        $subTable = Container::getInstance()->make($subDef->tableClass)->withContext($childContext);
        $subTable = $subDef->apply($subTable, $parentModel, $request);

        return $subTable->withContext(
            $subTable->context()
                ->withBoundParent($currentTable, $parentModel)
                ->withScope($linkScopeToken, $rootTable::class, $definition->routeNamePrefix, $prefixChain),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $currentTable
     * @param  AbstractTable<mixed>  $rootTable
     * @param  list<array{type: 'sub_table'|'table_modal', key: string, row_key: string}>  $prefixChain
     * @return AbstractTable<mixed>
     */
    private function resolveTableModalLink(
        AbstractTable $currentTable,
        AbstractTable $rootTable,
        TableRouteDefinition $definition,
        string $actionKey,
        string $encodedParentKey,
        string $linkScopeToken,
        array $prefixChain,
        Request $request,
    ): AbstractTable {
        $parentModel = $encodedParentKey !== ''
            ? $this->loadScopedParentRow($currentTable, $encodedParentKey, $request)
            : null;

        $action = $this->findTableModalAction($currentTable, $actionKey, $parentModel, $request);

        if (! $action instanceof Action || ! $action->isTableModal() || $action->getTableModalClass() === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $currentConfig = $currentTable->resolveConfig();

        if (! PolicyResolver::authorizeAction($action, $currentTable, $currentConfig, $request, $parentModel)) {
            throw UnauthorizedMessageResolver::exception($request, 'execute this action');
        }

        $childContext = $currentTable->context()->withScope(
            $linkScopeToken,
            $rootTable::class,
            $definition->routeNamePrefix,
            $prefixChain,
        );

        if ($parentModel !== null) {
            $childContext = $childContext->withBoundParent($currentTable, $parentModel);
        }

        /** @var AbstractTable<mixed> $subTable */
        $subTable = Container::getInstance()->make($action->getTableModalClass())->withContext($childContext);
        $configure = $action->getTableModalConfigure();

        if ($configure !== null) {
            $configured = $configure($subTable, $parentModel, $request);

            if ($configured instanceof AbstractTable) {
                $subTable = $configured;
            }
        }

        $preserved = $subTable->context()->withScope(
            $linkScopeToken,
            $rootTable::class,
            $definition->routeNamePrefix,
            $prefixChain,
        );

        if ($parentModel !== null) {
            $preserved = $preserved->withBoundParent($currentTable, $parentModel);
        }

        return $subTable->withContext($preserved);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function loadScopedParentRow(AbstractTable $table, string $encodedRowKey, Request $request): Model
    {
        $config = $table->resolveConfig();

        try {
            $decodedId = $this->rowKeyEncoders
                ->encoder($config->getRowKeyEncoder())
                ->decode(
                    $encodedRowKey,
                    $this->rowKeyEncoders->tableScope($table),
                    $this->rowKeyEncoders->routeScope($table),
                    $this->rowKeyEncoders->actorScope($request),
                );
        } catch (InvalidRowKeyException) {
            throw InvalidScopeTokenException::verificationFailed();
        }

        $query = $table->query();
        $qualifiedKey = $query->getModel()->qualifyColumn($config->getRowKey());
        $model = $query->where($qualifiedKey, $decodedId)->first();

        if (! $model instanceof Model) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        return $model;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private function findTableModalAction(
        AbstractTable $table,
        string $actionKey,
        ?Model $parentModel,
        Request $request,
    ): ?Action {
        $config = $table->resolveConfig();
        $builder = TableBuilder::resolve($table, $config, $request);

        if ($parentModel === null) {
            return $this->findActionInItems($builder->headerActions(), $actionKey, $request);
        }

        $rowAction = $this->findActionInItems($builder->rowActions(), $actionKey, $request);

        if ($rowAction instanceof Action) {
            return $rowAction;
        }

        $rowComponent = $table->rowComponent();

        if ($rowComponent instanceof ExpandableRow && PolicyResolver::authorizeExpandableRow($rowComponent, $table, $config, $request, $parentModel)) {
            $detailAction = $this->findActionInItems(
                $rowComponent->buildDetail($parentModel, $request)->getActionItems(),
                $actionKey,
                $request,
            );

            if ($detailAction instanceof Action) {
                return $detailAction;
            }
        }

        return null;
    }

    /**
     * @param  list<Action<mixed>|ActionGroup>  $items
     */
    private function findActionInItems(array $items, string $actionKey, Request $request): ?Action
    {
        foreach ($items as $item) {
            if ($item instanceof ActionGroup) {
                if (! $item->isAuthorized($request)) {
                    continue;
                }

                foreach ($item->getActions() as $child) {
                    if ($child->getKey() === $actionKey) {
                        return $child;
                    }
                }

                continue;
            }

            if ($item instanceof Action && $item->getKey() === $actionKey) {
                return $item;
            }
        }

        return null;
    }
}
