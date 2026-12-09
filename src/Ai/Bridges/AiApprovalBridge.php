<?php

declare(strict_types=1);

namespace Tabula\Ai\Bridges;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ActionGroup;
use Tabula\Ai\AiConfig;
use Tabula\Ai\DTO\ResolvedApprovalTriageContext;
use Tabula\Columns\Column;
use Tabula\Columns\MoneyColumn;
use Tabula\Columns\NumberColumn;
use Tabula\Components\Cells\MaskedTextCell;
use Tabula\Components\Cells\MoneyCell;
use Tabula\Components\Cells\NumberCell;
use Tabula\Filters\NumberRangeFilter;
use Tabula\Query\TableQueryEngine;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Throwable;
use WeakMap;

/**
 * Zero-hard-coupling runtime bridge probing FEAT-03 approval chains and optional FEAT-14 AI bulk action capabilities.
 */
final class AiApprovalBridge
{
    /** @var array<string, string> */
    private const array DEFAULT_CLASS_MAP = [
        'approval_chain' => 'Tabula\\Approvals\\ApprovalChain',
        'approval_engine' => 'Tabula\\Approvals\\ApprovalEngine',
        'approval_manager' => 'Tabula\\Approvals\\ApprovalManager',
        'null_approval_store' => 'Tabula\\Approvals\\Stores\\NullApprovalStore',
        'database_approval_store' => 'Tabula\\Approvals\\Stores\\DatabaseApprovalStore',
        'json_column_approval_store' => 'Tabula\\Approvals\\Stores\\JsonColumnApprovalStore',
        'approval_plugin' => 'Tabula\\Plugins\\ApprovalPlugin',
        'approval_filter' => 'Tabula\\Filters\\ApprovalFilter',
        'approval_status_cell' => 'Tabula\\Components\\Cells\\ApprovalStatusCell',
        'approval_action' => 'Tabula\\Actions\\ApprovalAction',
        'ai_action_driver' => 'Tabula\\Contracts\\TableAiActionDriver',
    ];

    /** @var WeakMap<Request, array<string, ?ResolvedApprovalTriageContext>>|null */
    private static ?WeakMap $requestCache = null;

    private static bool $fakeUnavailable = false;

    /** @var array<string, string> */
    private static array $testClassMap = [];

    private static ?object $fakeApprovalManager = null;

    private static ?Closure $fakeFeat14Resolver = null;

    /**
     * @internal
     */
    public static function fakeUnavailable(bool $unavailable = true): void
    {
        self::$fakeUnavailable = $unavailable;
        self::flushRequestCache();
    }

    /**
     * @internal
     *
     * @param  array<string, string>  $map
     */
    public static function useClassMapForTesting(array $map): void
    {
        self::$testClassMap = $map;
        self::flushRequestCache();
    }

    /**
     * @internal
     */
    public static function fakeApprovalManagerForTesting(?object $manager): void
    {
        self::$fakeApprovalManager = $manager;
        self::flushRequestCache();
    }

    /**
     * @internal
     */
    public static function fakeFeat14CapabilitiesForTesting(?Closure $callback): void
    {
        self::$fakeFeat14Resolver = $callback;
        self::flushRequestCache();
    }

    /**
     * @internal
     */
    public static function resetForTesting(): void
    {
        self::$fakeUnavailable = false;
        self::$testClassMap = [];
        self::$fakeApprovalManager = null;
        self::$fakeFeat14Resolver = null;
        self::flushRequestCache();
    }

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$requestCache === null) {
            return;
        }

        if ($request === null) {
            self::$requestCache = null;

            return;
        }

        unset(self::$requestCache[$request]);
    }

    public static function className(string $key): string
    {
        return self::$testClassMap[$key] ?? self::DEFAULT_CLASS_MAP[$key] ?? '';
    }

    public static function isFeatureInstalled(): bool
    {
        if (self::$fakeUnavailable) {
            return false;
        }

        $chainClass = self::className('approval_chain');
        $engineClass = self::className('approval_engine');
        $managerClass = self::className('approval_manager');

        return $chainClass !== '' && class_exists($chainClass)
            && $engineClass !== '' && class_exists($engineClass)
            && $managerClass !== '' && class_exists($managerClass);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public static function isAvailableForTable(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): bool {
        return self::resolveContext($table, $config, $aiConfig, $request) !== null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public function resolve(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): ?ResolvedApprovalTriageContext {
        return self::resolveContext($table, $config, $aiConfig, $request);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    public static function resolveContext(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): ?ResolvedApprovalTriageContext {
        if (! $aiConfig->allowsApprovalTriage() || ! self::isFeatureInstalled()) {
            return null;
        }

        self::$requestCache ??= new WeakMap;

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

        $bucket = self::$requestCache[$request] ?? [];

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $resolved = self::discoverContext($table, $config, $aiConfig, $request);

        $bucket = self::$requestCache[$request] ?? [];
        $bucket[$cacheKey] = $resolved;
        self::$requestCache[$request] = $bucket;

        return $resolved;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private static function discoverContext(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
    ): ?ResolvedApprovalTriageContext {
        $builder = TableBuilder::resolve($table, $config, $request);
        $chain = self::discoverChain($builder, $config, $aiConfig);

        if ($chain === null) {
            return null;
        }

        $store = self::resolveStore($chain);

        if ($store === null) {
            return null;
        }

        $nullStoreFqcn = self::className('null_approval_store');

        if ($nullStoreFqcn !== '' && is_a($store, $nullStoreFqcn)) {
            return null;
        }

        $chainKey = method_exists($chain, 'getKey') ? (string) $chain->getKey() : '';

        if ($chainKey === '') {
            return null;
        }

        $stages = self::extractStageDescriptors($chain);
        $targets = TableQueryEngine::resolveSensitiveColumnTargets($builder);
        $sensitiveKeys = $targets['keys'];
        $sensitiveAttributes = $targets['attributes'];
        $excludedColumns = array_flip($aiConfig->getExcludedColumns());
        $excludedFilters = array_flip($aiConfig->getExcludedFilters());

        [$approvalFilterKey, $approvalFilterOptions] = self::discoverApprovalFilter(
            $builder,
            $chainKey,
            $excludedFilters,
            $sensitiveAttributes,
            $request,
        );

        $pendingMyApprovalTabKey = self::discoverPendingMyApprovalTab(
            $builder,
            $chainKey,
            $sensitiveAttributes,
            $request,
        );

        [$bulkActionKey, $bulkActionLabel, $bulkAllowsPartialFailures, $handoffMode] = self::discoverBulkReviewAction(
            $builder,
            $table,
            $config,
            $aiConfig,
            $chainKey,
            $request,
        );

        $amountMeta = self::resolveSafeAmountConfig(
            $builder,
            $aiConfig,
            $excludedColumns,
            $excludedFilters,
            $sensitiveKeys,
            $sensitiveAttributes,
            $request,
        );

        $hasMakerChecker = method_exists($chain, 'getMakerChecker') && $chain->getMakerChecker() !== null;

        return new ResolvedApprovalTriageContext(
            chain: $chain,
            chainKey: $chainKey,
            store: $store,
            stages: $stages,
            approvalFilterKey: $approvalFilterKey,
            approvalFilterOptions: $approvalFilterOptions,
            pendingMyApprovalTabKey: $pendingMyApprovalTabKey,
            amountColumnKey: $amountMeta['amount_column_key'],
            amountAttribute: $amountMeta['amount_attribute'],
            amountJsonPath: $amountMeta['amount_json_path'],
            amountDivisor: $amountMeta['amount_divisor'],
            currencyColumnKey: $amountMeta['currency_column_key'],
            currencyAttribute: $amountMeta['currency_attribute'],
            defaultCurrency: $amountMeta['default_currency'],
            amountFilterKey: $amountMeta['amount_filter_key'],
            amountFilterMultiplier: $amountMeta['amount_filter_multiplier'],
            reviewBulkActionKey: $bulkActionKey,
            reviewBulkActionLabel: $bulkActionLabel,
            reviewBulkAllowsPartialFailures: $bulkAllowsPartialFailures,
            hasMakerChecker: $hasMakerChecker,
            handoffMode: $handoffMode,
        );
    }

    private static function discoverChain(TableBuilder $builder, TableConfig $config, AiConfig $aiConfig): ?object
    {
        $chainFqcn = self::className('approval_chain');

        if ($chainFqcn === '' || ! class_exists($chainFqcn)) {
            return null;
        }

        // 1. Explicit chain bound on AiConfig::approvalTriage(true, $chain).
        $explicitChain = $aiConfig->getApprovalTriageChain();

        if ($explicitChain !== null) {
            return is_a($explicitChain, $chainFqcn) ? $explicitChain : null;
        }

        // 2. ApprovalPlugin in table plugins or global tabula.plugins.
        $pluginFqcn = self::className('approval_plugin');

        if ($pluginFqcn !== '' && class_exists($pluginFqcn)) {
            $pluginCandidates = array_merge($config->getPlugins(), ContainerConfig::array('tabula.plugins'));

            foreach ($pluginCandidates as $entry) {
                $plugin = $entry;

                if (is_string($entry) && $entry !== '' && is_a($entry, $pluginFqcn, true)) {
                    try {
                        $plugin = Container::getInstance()->make($entry);
                    } catch (Throwable) {
                        $plugin = null;
                    }
                }

                if (is_object($plugin) && is_a($plugin, $pluginFqcn)) {
                    $chain = self::extractChainFromObject($plugin);

                    if ($chain !== null && is_a($chain, $chainFqcn)) {
                        return $chain;
                    }
                }
            }
        }

        // 3. ApprovalAction in flattened bulkActions() or rowActions().
        $actionFqcn = self::className('approval_action');

        if ($actionFqcn !== '' && class_exists($actionFqcn)) {
            $actions = array_merge(
                ActionGroup::flatten($builder->bulkActions()),
                ActionGroup::flatten($builder->rowActions()),
            );

            foreach ($actions as $action) {
                if (is_a($action, $actionFqcn)) {
                    $chain = self::extractChainFromObject($action);

                    if ($chain !== null && is_a($chain, $chainFqcn)) {
                        return $chain;
                    }
                }
            }
        }

        // 4. ApprovalFilter in filters().
        $filterFqcn = self::className('approval_filter');

        if ($filterFqcn !== '' && class_exists($filterFqcn)) {
            foreach ($builder->filters() as $filter) {
                if (is_a($filter, $filterFqcn)) {
                    $chain = self::extractChainFromObject($filter);

                    if ($chain !== null && is_a($chain, $chainFqcn)) {
                        return $chain;
                    }
                }
            }
        }

        // 5. ApprovalStatusCell in columns().
        $cellFqcn = self::className('approval_status_cell');

        if ($cellFqcn !== '' && class_exists($cellFqcn)) {
            foreach ($builder->columns() as $column) {
                $component = $column->getComponent();

                if (is_a($component, $cellFqcn)) {
                    $chain = self::extractChainFromObject($component);

                    if ($chain !== null && is_a($chain, $chainFqcn)) {
                        return $chain;
                    }
                }
            }
        }

        return null;
    }

    private static function extractChainFromObject(object $object): ?object
    {
        if (method_exists($object, 'getApprovalChain')) {
            $chain = $object->getApprovalChain();

            return is_object($chain) ? $chain : null;
        }

        if (method_exists($object, 'getChain')) {
            $chain = $object->getChain();

            return is_object($chain) ? $chain : null;
        }

        if (property_exists($object, 'chain') && is_object($object->chain)) {
            return $object->chain;
        }

        return null;
    }

    private static function resolveStore(object $chain): ?object
    {
        $manager = self::$fakeApprovalManager;

        if ($manager === null) {
            $managerFqcn = self::className('approval_manager');

            if ($managerFqcn === '' || ! class_exists($managerFqcn)) {
                return null;
            }

            try {
                $manager = Container::getInstance()->make($managerFqcn);
            } catch (Throwable) {
                return null;
            }
        }

        $chainFqcn = self::className('approval_chain');

        if ($chainFqcn !== '' && is_a($chain, $chainFqcn) && method_exists($manager, 'resolveForChain')) {
            try {
                $store = $manager->resolveForChain($chain);

                return is_object($store) ? $store : null;
            } catch (Throwable) {
                return null;
            }
        }

        if (! method_exists($manager, 'driver')) {
            return null;
        }

        $storeDriver = method_exists($chain, 'getStoreDriver') ? $chain->getStoreDriver() : null;

        try {
            $store = $manager->driver(is_string($storeDriver) ? $storeDriver : null);
        } catch (Throwable) {
            return null;
        }

        return is_object($store) ? $store : null;
    }

    /**
     * @return list<array{key: string, label: string, order: int, min_approvals: int, sla_hours: int|float|null}>
     */
    private static function extractStageDescriptors(object $chain): array
    {
        $rawStages = method_exists($chain, 'getStages') ? $chain->getStages() : [];

        if (! is_iterable($rawStages)) {
            return [];
        }

        $descriptors = [];
        $order = 1;

        foreach ($rawStages as $stage) {
            if (! is_object($stage) || ! method_exists($stage, 'getKey')) {
                continue;
            }

            $key = (string) $stage->getKey();

            if ($key === '') {
                continue;
            }

            $label = method_exists($stage, 'getLabel') ? (string) $stage->getLabel() : Str::headline($key);
            $minApprovals = method_exists($stage, 'getMinApprovals') ? max(1, (int) $stage->getMinApprovals()) : 1;
            $rawSla = method_exists($stage, 'getSlaHours') ? $stage->getSlaHours() : null;
            $slaHours = (is_int($rawSla) || is_float($rawSla)) ? $rawSla : null;

            $descriptors[] = [
                'key' => $key,
                'label' => $label,
                'order' => $order,
                'min_approvals' => $minApprovals,
                'sla_hours' => $slaHours,
            ];
            $order++;
        }

        return $descriptors;
    }

    /**
     * @param  array<string, int>  $excludedFilters
     * @param  array<string, true>  $sensitiveAttributes
     * @return array{0: string|null, 1: list<string>}
     */
    private static function discoverApprovalFilter(
        TableBuilder $builder,
        string $chainKey,
        array $excludedFilters,
        array $sensitiveAttributes,
        Request $request,
    ): array {
        $filterFqcn = self::className('approval_filter');

        if ($filterFqcn === '' || ! class_exists($filterFqcn)) {
            return [null, []];
        }

        foreach ($builder->filters() as $filter) {
            if (! is_a($filter, $filterFqcn) || ! $filter->isVisible($request)) {
                continue;
            }

            $filterKey = $filter->getKey();

            if (isset($excludedFilters[$filterKey]) || TableQueryEngine::matchesSensitiveTarget($filterKey, $sensitiveAttributes)) {
                continue;
            }

            $filterChain = self::extractChainFromObject($filter);

            if ($filterChain !== null && method_exists($filterChain, 'getKey') && (string) $filterChain->getKey() !== $chainKey) {
                continue;
            }

            $schema = $filter->toSchema($request);
            $options = [];

            foreach (is_array($schema['options'] ?? null) ? $schema['options'] : [] as $option) {
                if (is_array($option) && is_scalar($option['value'] ?? null) && (string) $option['value'] !== '') {
                    $options[] = (string) $option['value'];
                }
            }

            return [$filterKey, array_values(array_unique($options))];
        }

        return [null, []];
    }

    /**
     * @param  array<string, true>  $sensitiveAttributes
     */
    private static function discoverPendingMyApprovalTab(
        TableBuilder $builder,
        string $chainKey,
        array $sensitiveAttributes,
        Request $request,
    ): ?string {
        foreach ($builder->tabs() as $tab) {
            if (! $tab->isAuthorized($request)) {
                continue;
            }

            $tabKey = $tab->getKey();

            if (TableQueryEngine::matchesSensitiveTarget($tabKey, $sensitiveAttributes)) {
                continue;
            }

            if (method_exists($tab, 'getApprovalChain')) {
                $tabChain = $tab->getApprovalChain();

                if (is_object($tabChain) && method_exists($tabChain, 'getKey') && (string) $tabChain->getKey() === $chainKey) {
                    return $tabKey;
                }
            }

            if (method_exists($tab, 'isPendingMyApproval') && $tab->isPendingMyApproval()) {
                return $tabKey;
            }

            if ($tabKey === 'pending_my_approval') {
                return $tabKey;
            }
        }

        return null;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{0: string|null, 1: string|null, 2: bool, 3: 'feat14_confirm_modal'|'feat03_filter_and_select'|null}
     */
    private static function discoverBulkReviewAction(
        TableBuilder $builder,
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        string $chainKey,
        Request $request,
    ): array {
        $actionFqcn = self::className('approval_action');

        if ($actionFqcn === '' || ! class_exists($actionFqcn)) {
            return [null, null, false, null];
        }

        $flattened = [];

        foreach ($builder->bulkActions() as $item) {
            if ($item instanceof ActionGroup) {
                if (! $item->isAuthorized($request)) {
                    continue;
                }

                foreach ($item->getActions() as $child) {
                    $flattened[] = $child;
                }

                continue;
            }

            if ($item instanceof Action) {
                $flattened[] = $item;
            }
        }

        foreach ($flattened as $action) {
            if (! is_a($action, $actionFqcn)) {
                continue;
            }

            $actionChain = self::extractChainFromObject($action);

            if ($actionChain === null || ! method_exists($actionChain, 'getKey') || (string) $actionChain->getKey() !== $chainKey) {
                continue;
            }

            if (! PolicyResolver::authorizeAction($action, $table, $config, $request)) {
                continue;
            }

            $allowsPartial = method_exists($action, 'allowsPartialFailures') && (bool) $action->allowsPartialFailures();
            $handoffMode = self::resolveHandoffMode($table, $config, $aiConfig, $request, $action);

            return [
                $action->getKey(),
                $action->getLabel(null, $request),
                $allowsPartial,
                $handoffMode,
            ];
        }

        return [null, null, false, null];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return 'feat14_confirm_modal'|'feat03_filter_and_select'
     */
    private static function resolveHandoffMode(
        AbstractTable $table,
        TableConfig $config,
        AiConfig $aiConfig,
        Request $request,
        Action $bulkAction,
    ): string {
        if (self::$fakeFeat14Resolver !== null) {
            $result = (self::$fakeFeat14Resolver)($table, $config, $aiConfig, $request, $bulkAction);

            if ($result === 'feat14_confirm_modal' || $result === true) {
                return 'feat14_confirm_modal';
            }

            return 'feat03_filter_and_select';
        }

        $aiActionDriverFqcn = self::className('ai_action_driver');
        $hasFeat14Contract = $aiActionDriverFqcn !== '' && (interface_exists($aiActionDriverFqcn) || class_exists($aiActionDriverFqcn));

        if ($hasFeat14Contract
            && method_exists($aiConfig, 'allowsBulkActions')
            && $aiConfig->allowsBulkActions()
            && PolicyResolver::authorizeAi($aiConfig, 'bulk_actions', $table, $config, $request)
            && method_exists($bulkAction, 'isAiCallable')
            && $bulkAction->isAiCallable()
        ) {
            return 'feat14_confirm_modal';
        }

        return 'feat03_filter_and_select';
    }

    /**
     * @param  array<string, int>  $excludedColumns
     * @param  array<string, int>  $excludedFilters
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @return array{
     *     amount_column_key: string|null,
     *     amount_attribute: string|null,
     *     amount_json_path: string|null,
     *     amount_divisor: float,
     *     currency_column_key: string|null,
     *     currency_attribute: string|null,
     *     default_currency: string,
     *     amount_filter_key: string|null,
     *     amount_filter_multiplier: float,
     * }
     */
    private static function resolveSafeAmountConfig(
        TableBuilder $builder,
        AiConfig $aiConfig,
        array $excludedColumns,
        array $excludedFilters,
        array $sensitiveKeys,
        array $sensitiveAttributes,
        Request $request,
    ): array {
        $amountConfig = $aiConfig->getApprovalTriageAmountConfig();
        $explicitAmountCol = $amountConfig['column'];
        $explicitCurrencyCol = $amountConfig['currency_column'];
        $defaultCurrency = $amountConfig['default_currency'];
        $divisor = $amountConfig['divisor'];

        $resolvedColumn = null;

        if ($explicitAmountCol !== null) {
            if (self::isTargetBlocked($explicitAmountCol, $excludedColumns, $sensitiveKeys, $sensitiveAttributes)) {
                return self::emptyAmountMeta($defaultCurrency);
            }

            foreach ($builder->columns() as $col) {
                if ($col->getKey() === $explicitAmountCol || $col->getAttribute() === $explicitAmountCol) {
                    $resolvedColumn = $col;

                    break;
                }
            }

            if ($resolvedColumn === null || ! self::isColumnSafe($resolvedColumn, $request, $excludedColumns, $sensitiveKeys, $sensitiveAttributes)) {
                return self::emptyAmountMeta($defaultCurrency);
            }
        } else {
            // Auto-detect first visible, non-masked, non-excluded MoneyColumn/MoneyCell.
            foreach ($builder->columns() as $col) {
                if (! self::isColumnSafe($col, $request, $excludedColumns, $sensitiveKeys, $sensitiveAttributes)) {
                    continue;
                }

                if ($col instanceof MoneyColumn || $col->getComponent() instanceof MoneyCell) {
                    $resolvedColumn = $col;
                    $component = $col->getComponent();

                    if ($component instanceof MoneyCell) {
                        $divisor = $component->isInCents() ? 100.0 : 1.0;
                        $defaultCurrency = self::sanitizeCurrency($component->getCurrency(), $defaultCurrency);
                        $explicitCurrencyCol ??= $component->getCurrencyColumn();
                    } else {
                        $divisor = self::inferDivisor($col);
                    }

                    break;
                }
            }

            // Fallback: numeric column with declared currency metadata or explicit currency column.
            if ($resolvedColumn === null) {
                foreach ($builder->columns() as $col) {
                    if (! self::isColumnSafe($col, $request, $excludedColumns, $sensitiveKeys, $sensitiveAttributes)) {
                        continue;
                    }

                    $meta = $col->getMeta();
                    $hasCurrencyMeta = is_string($meta['currency'] ?? null) || is_string($meta['currency_column'] ?? null);
                    $isNumeric = $col instanceof NumberColumn || $col->getComponent() instanceof NumberCell;

                    if ($isNumeric && ($hasCurrencyMeta || $explicitCurrencyCol !== null)) {
                        $resolvedColumn = $col;
                        $divisor = self::inferDivisor($col);

                        if (is_string($meta['currency'] ?? null)) {
                            $defaultCurrency = self::sanitizeCurrency($meta['currency'], $defaultCurrency);
                        }

                        if ($explicitCurrencyCol === null && is_string($meta['currency_column'] ?? null)) {
                            $explicitCurrencyCol = $meta['currency_column'];
                        }

                        break;
                    }
                }
            }
        }

        if ($resolvedColumn === null) {
            return self::emptyAmountMeta($defaultCurrency);
        }

        if ($explicitCurrencyCol === null && $resolvedColumn->getComponent() instanceof MoneyCell) {
            $explicitCurrencyCol = $resolvedColumn->getComponent()->getCurrencyColumn();
        }

        [$currencyKey, $currencyAttr] = self::resolveSafeCurrencyColumn(
            $builder,
            $explicitCurrencyCol,
            $request,
            $excludedColumns,
            $sensitiveKeys,
            $sensitiveAttributes,
        );

        [$amountFilterKey, $amountFilterMultiplier] = self::resolveMatchingAmountFilter(
            $builder,
            $resolvedColumn->getKey(),
            $resolvedColumn->getAttribute(),
            $excludedColumns,
            $excludedFilters,
            $sensitiveAttributes,
            $request,
        );

        return [
            'amount_column_key' => $resolvedColumn->getKey(),
            'amount_attribute' => $resolvedColumn->getAttribute(),
            'amount_json_path' => $resolvedColumn->getJsonPath(),
            'amount_divisor' => $divisor > 0.0 ? $divisor : 1.0,
            'currency_column_key' => $currencyKey,
            'currency_attribute' => $currencyAttr,
            'default_currency' => $defaultCurrency,
            'amount_filter_key' => $amountFilterKey,
            'amount_filter_multiplier' => $amountFilterMultiplier,
        ];
    }

    /**
     * @param  Column<mixed>  $column
     * @param  array<string, int>  $excludedColumns
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     */
    private static function isColumnSafe(
        Column $column,
        Request $request,
        array $excludedColumns,
        array $sensitiveKeys,
        array $sensitiveAttributes,
    ): bool {
        if (! $column->isVisible($request)) {
            return false;
        }

        if ($column->getComponent() instanceof MaskedTextCell) {
            return false;
        }

        if (self::isTargetBlocked($column->getKey(), $excludedColumns, $sensitiveKeys, $sensitiveAttributes)) {
            return false;
        }

        if (self::isTargetBlocked($column->getAttribute(), $excludedColumns, $sensitiveKeys, $sensitiveAttributes)) {
            return false;
        }

        if ($column->getJsonPath() !== null
            && self::isTargetBlocked($column->getJsonPath(), $excludedColumns, $sensitiveKeys, $sensitiveAttributes)) {
            return false;
        }

        return true;
    }

    /**
     * @param  array<string, int>  $excludedColumns
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     */
    private static function isTargetBlocked(
        string $target,
        array $excludedColumns,
        array $sensitiveKeys,
        array $sensitiveAttributes,
    ): bool {
        return isset($excludedColumns[$target])
            || isset($sensitiveKeys[$target])
            || TableQueryEngine::matchesSensitiveTarget($target, $sensitiveAttributes);
    }

    /**
     * @param  array<string, int>  $excludedColumns
     * @param  array<string, true>  $sensitiveKeys
     * @param  array<string, true>  $sensitiveAttributes
     * @return array{0: string|null, 1: string|null}
     */
    private static function resolveSafeCurrencyColumn(
        TableBuilder $builder,
        ?string $currencyColName,
        Request $request,
        array $excludedColumns,
        array $sensitiveKeys,
        array $sensitiveAttributes,
    ): array {
        if ($currencyColName === null || trim($currencyColName) === '') {
            return [null, null];
        }

        $target = trim($currencyColName);

        if (self::isTargetBlocked($target, $excludedColumns, $sensitiveKeys, $sensitiveAttributes)) {
            return [null, null];
        }

        foreach ($builder->columns() as $col) {
            if ($col->getKey() === $target || $col->getAttribute() === $target) {
                if (! self::isColumnSafe($col, $request, $excludedColumns, $sensitiveKeys, $sensitiveAttributes)) {
                    return [null, null];
                }

                return [$col->getKey(), $col->getAttribute()];
            }
        }

        return [$target, $target];
    }

    /**
     * @param  array<string, int>  $excludedColumns
     * @param  array<string, int>  $excludedFilters
     * @param  array<string, true>  $sensitiveAttributes
     * @return array{0: string|null, 1: float}
     */
    private static function resolveMatchingAmountFilter(
        TableBuilder $builder,
        string $amountColKey,
        string $amountAttr,
        array $excludedColumns,
        array $excludedFilters,
        array $sensitiveAttributes,
        Request $request,
    ): array {
        foreach ($builder->filters() as $filter) {
            if (! $filter instanceof NumberRangeFilter || ! $filter->isVisible($request)) {
                continue;
            }

            $fKey = $filter->getKey();
            $fCol = $filter->getColumn();

            if (isset($excludedFilters[$fKey])
                || isset($excludedColumns[$fKey])
                || isset($excludedColumns[$fCol])
                || TableQueryEngine::matchesSensitiveTarget($fKey, $sensitiveAttributes)
                || TableQueryEngine::matchesSensitiveTarget($fCol, $sensitiveAttributes)
            ) {
                continue;
            }

            if ($fKey === $amountColKey || $fCol === $amountColKey || $fCol === $amountAttr || $fKey === $amountAttr) {
                $mult = (float) $filter->getMultiplier();

                return [$fKey, $mult > 0.0 ? $mult : 1.0];
            }
        }

        return [null, 1.0];
    }

    /**
     * @param  Column<mixed>  $column
     */
    private static function inferDivisor(Column $column): float
    {
        if (str_ends_with(strtolower($column->getKey()), '_cents')
            || str_ends_with(strtolower($column->getAttribute()), '_cents')
        ) {
            return 100.0;
        }

        return 1.0;
    }

    private static function sanitizeCurrency(string $raw, string $fallback): string
    {
        $clean = strtoupper(substr((string) preg_replace('/[^A-Za-z]/', '', trim($raw)), 0, 6));

        return $clean !== '' ? $clean : $fallback;
    }

    /**
     * @return array{
     *     amount_column_key: null,
     *     amount_attribute: null,
     *     amount_json_path: null,
     *     amount_divisor: float,
     *     currency_column_key: null,
     *     currency_attribute: null,
     *     default_currency: string,
     *     amount_filter_key: null,
     *     amount_filter_multiplier: float,
     * }
     */
    private static function emptyAmountMeta(string $defaultCurrency): array
    {
        return [
            'amount_column_key' => null,
            'amount_attribute' => null,
            'amount_json_path' => null,
            'amount_divisor' => 1.0,
            'currency_column_key' => null,
            'currency_attribute' => null,
            'default_currency' => $defaultCurrency,
            'amount_filter_key' => null,
            'amount_filter_multiplier' => 1.0,
        ];
    }
}
