<?php

declare(strict_types=1);

namespace Tabula\Automations;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Tabula\AbstractTable;
use Tabula\Alerts\AlertConfig;
use Tabula\Alerts\TableAlertRecord;
use Tabula\Drivers\Preferences\PreferenceManager;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledExportRecord;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\Query\TableExecutionContext;
use Tabula\Security\PolicyResolver;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;
use Tabula\TableBuilder;
use Tabula\TableConfig;
use Tabula\TabulaManager;
use Tabula\Views\SavedViewData;

/**
 * Runtime owner rehydration, active-account verification, tenant validation, and multi-layer re-authorization guard.
 */
final class OwnerAuthorizationGuard
{
    public static function resolveTenantScope(Request $request, mixed $scopeResolver = null): ?string
    {
        $resolver = $scopeResolver
            ?? self::resolveTabulaTenantResolver()
            ?? ContainerConfig::get('tabula.preferences.drivers.database.scope_resolver');

        if ($resolver === null) {
            return null;
        }

        if ($resolver instanceof Closure) {
            $value = $resolver($request);
        } elseif (is_string($resolver) && $resolver !== '') {
            $instance = Container::getInstance()->make($resolver);
            $value = is_callable($instance) ? $instance($request) : null;
        } elseif (is_callable($resolver)) {
            $value = $resolver($request);
        } else {
            $value = null;
        }

        $normalized = ScalarNormalizer::toNullableString($value, allowBool: false);

        return $normalized !== null && $normalized !== '' ? $normalized : null;
    }

    public static function hasConfiguredScopeResolver(mixed $scopeResolver = null): bool
    {
        return ($scopeResolver
            ?? self::resolveTabulaTenantResolver()
            ?? ContainerConfig::get('tabula.preferences.drivers.database.scope_resolver')) !== null;
    }

    private static function resolveTabulaTenantResolver(): Closure|string|null
    {
        $container = Container::getInstance();

        if (! $container->bound(TabulaManager::class)) {
            return null;
        }

        return $container->make(TabulaManager::class)->tenantResolver();
    }

    /**
     * Morph-safe owner lookup + active-account check without mutating global Auth.
     *
     * @return array{owner: (Model&Authenticatable)|null, reason: string|null}
     */
    public static function loadActiveOwner(string $ownerType, string $ownerId): array
    {
        $resolvedClass = Relation::getMorphedModel($ownerType) ?? $ownerType;

        if (! is_string($resolvedClass) || $resolvedClass === '' || ! class_exists($resolvedClass)) {
            return ['owner' => null, 'reason' => 'owner_missing'];
        }

        if (! is_subclass_of($resolvedClass, Model::class) || ! is_subclass_of($resolvedClass, Authenticatable::class)) {
            return ['owner' => null, 'reason' => 'owner_missing'];
        }

        $owner = $resolvedClass::find($ownerId);

        if (! $owner instanceof Model || ! $owner instanceof Authenticatable) {
            return ['owner' => null, 'reason' => 'owner_missing'];
        }

        if (! self::isOwnerActive($owner)) {
            return ['owner' => null, 'reason' => 'owner_inactive'];
        }

        return ['owner' => $owner, 'reason' => null];
    }

    public static function isOwnerActive(Authenticatable $owner): bool
    {
        $resolver = ContainerConfig::get('tabula.automations.owner_active_resolver');

        if ($resolver !== null) {
            if ($resolver instanceof Closure) {
                return (bool) $resolver($owner);
            }

            if (is_string($resolver) && $resolver !== '') {
                $instance = Container::getInstance()->make($resolver);

                return is_callable($instance) ? (bool) $instance($owner) : false;
            }

            if (is_callable($resolver)) {
                return (bool) $resolver($owner);
            }

            return false;
        }

        return ! method_exists($owner, 'trashed') || ! (bool) $owner->trashed();
    }

    /**
     * Re-authorize a persisted ScheduledExportRecord under its freshly rehydrated owner and request context.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     authorized: bool,
     *     owner: (Model&Authenticatable)|null,
     *     export_config: ExportConfig|null,
     *     schedule_config: ScheduledReportConfig|null,
     *     reason: string|null,
     * }
     */
    public static function authorizeScheduledExport(
        ScheduledExportRecord $record,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        TableExecutionContext $executionContext,
    ): array {
        $ownerResult = self::loadActiveOwner($record->ownerType, $record->ownerId);
        $owner = $ownerResult['owner'];

        if ($owner === null) {
            return [
                'authorized' => false,
                'owner' => null,
                'export_config' => null,
                'schedule_config' => null,
                'reason' => $ownerResult['reason'],
            ];
        }

        $request->setUserResolver(static fn (): Model&Authenticatable => $owner);

        $contextFailure = self::validateExecutionContextForAutomation($table, $request, $executionContext);

        if ($contextFailure !== null) {
            return [
                'authorized' => false,
                'owner' => $owner,
                'export_config' => null,
                'schedule_config' => null,
                'reason' => $contextFailure,
            ];
        }

        $scopeResolver = ContainerConfig::get('tabula.scheduled_reports.drivers.database.scope_resolver');

        if (! self::matchesTenantScope($record->tenantScope, $request, $executionContext, $scopeResolver)) {
            return [
                'authorized' => false,
                'owner' => $owner,
                'export_config' => null,
                'schedule_config' => null,
                'reason' => 'tenant_mismatch',
            ];
        }

        if (! PolicyResolver::authorizeTable($table, $config, $request)) {
            return [
                'authorized' => false,
                'owner' => $owner,
                'export_config' => null,
                'schedule_config' => null,
                'reason' => 'table_unauthorized',
            ];
        }

        $exportConfig = $table->export();
        $scheduleConfig = $exportConfig?->getScheduledReportConfig();

        if ($exportConfig === null || $scheduleConfig === null) {
            return [
                'authorized' => false,
                'owner' => $owner,
                'export_config' => null,
                'schedule_config' => null,
                'reason' => 'export_unauthorized',
            ];
        }

        if (! PolicyResolver::authorizeExport($exportConfig, $table, $config, $request)
            || ! PolicyResolver::authorizeScheduledReports($scheduleConfig, $table, $config, $request)) {
            return [
                'authorized' => false,
                'owner' => $owner,
                'export_config' => null,
                'schedule_config' => null,
                'reason' => 'export_unauthorized',
            ];
        }

        if ($record->savedViewId !== null && $record->savedViewId !== '') {
            if (self::resolveVisibleSavedView($record->savedViewId, $table, $config, $request) === null) {
                return [
                    'authorized' => false,
                    'owner' => $owner,
                    'export_config' => null,
                    'schedule_config' => null,
                    'reason' => 'view_inaccessible',
                ];
            }
        }

        return [
            'authorized' => true,
            'owner' => $owner,
            'export_config' => $exportConfig,
            'schedule_config' => $scheduleConfig,
            'reason' => null,
        ];
    }

    /**
     * Re-authorize a persisted TableAlertRecord under its freshly rehydrated owner and request context.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array{
     *     authorized: bool,
     *     owner: (Model&Authenticatable)|null,
     *     alert_config: AlertConfig|null,
     *     reason: string|null,
     * }
     */
    public static function authorizeAlert(
        TableAlertRecord $record,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        TableExecutionContext $executionContext,
    ): array {
        $ownerResult = self::loadActiveOwner($record->ownerType, $record->ownerId);
        $owner = $ownerResult['owner'];

        if ($owner === null) {
            return [
                'authorized' => false,
                'owner' => null,
                'alert_config' => null,
                'reason' => $ownerResult['reason'],
            ];
        }

        $request->setUserResolver(static fn (): Model&Authenticatable => $owner);

        $contextFailure = self::validateExecutionContextForAutomation($table, $request, $executionContext);

        if ($contextFailure !== null) {
            return [
                'authorized' => false,
                'owner' => $owner,
                'alert_config' => null,
                'reason' => $contextFailure,
            ];
        }

        $scopeResolver = ContainerConfig::get('tabula.alerts.drivers.database.scope_resolver');

        if (! self::matchesTenantScope($record->tenantScope, $request, $executionContext, $scopeResolver)) {
            return [
                'authorized' => false,
                'owner' => $owner,
                'alert_config' => null,
                'reason' => 'tenant_mismatch',
            ];
        }

        if (! PolicyResolver::authorizeTable($table, $config, $request)) {
            return [
                'authorized' => false,
                'owner' => $owner,
                'alert_config' => null,
                'reason' => 'table_unauthorized',
            ];
        }

        $alertConfig = $table->alerts();

        if ($alertConfig === null || ! PolicyResolver::authorizeAlerts($alertConfig, $table, $config, $request)) {
            return [
                'authorized' => false,
                'owner' => $owner,
                'alert_config' => null,
                'reason' => 'alert_unauthorized',
            ];
        }

        if ($record->savedViewId !== null && $record->savedViewId !== '') {
            if (self::resolveVisibleSavedView($record->savedViewId, $table, $config, $request) === null) {
                return [
                    'authorized' => false,
                    'owner' => $owner,
                    'alert_config' => null,
                    'reason' => 'view_inaccessible',
                ];
            }
        }

        return [
            'authorized' => true,
            'owner' => $owner,
            'alert_config' => $alertConfig,
            'reason' => null,
        ];
    }

    /**
     * Resolve a Saved View or Preset View visible to the current request user.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function resolveVisibleSavedView(
        string $savedViewId,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?TableBuilder $builder = null,
    ): ?SavedViewData {
        $resolvedBuilder = $builder ?? TableBuilder::resolve($table, $config, $request);

        foreach ($resolvedBuilder->presetViews() as $preset) {
            if (($preset->getId() === $savedViewId || $preset->getKey() === $savedViewId) && $preset->isAuthorized($request)) {
                return $preset->toSavedViewData($table->schemaVersion());
            }
        }

        if (! $config->allowsSavedViews()) {
            return null;
        }

        $container = Container::getInstance();
        $preferences = $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;

        $store = $preferences->resolveForTable($config);

        if (! $store->isServerBacked()) {
            return null;
        }

        foreach ($store->listViews($request, $table->name()) as $view) {
            if ($view->id === $savedViewId) {
                return $view;
            }
        }

        return null;
    }

    /**
     * Build a map of visible Saved View and Preset View IDs => names for the current request user.
     *
     * @param  AbstractTable<mixed>  $table
     * @return array<string, string>
     */
    public static function visibleSavedViewNames(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?TableBuilder $builder = null,
    ): array {
        $resolvedBuilder = $builder ?? TableBuilder::resolve($table, $config, $request);
        $names = [];

        foreach ($resolvedBuilder->presetViews() as $preset) {
            if ($preset->isAuthorized($request)) {
                $names[$preset->getId()] = $preset->getLabel();
                $names[$preset->getKey()] = $preset->getLabel();
            }
        }

        if (! $config->allowsSavedViews()) {
            return $names;
        }

        $container = Container::getInstance();
        $preferences = $container->bound(PreferenceManager::class)
            ? $container->make(PreferenceManager::class)
            : new PreferenceManager;

        $store = $preferences->resolveForTable($config);

        if ($store->isServerBacked()) {
            foreach ($store->listViews($request, $table->name()) as $view) {
                $names[$view->id] = $view->name;
            }
        }

        return $names;
    }

    /**
     * @param  AbstractTable<mixed>  $table
     */
    private static function validateExecutionContextForAutomation(
        AbstractTable $table,
        Request $request,
        TableExecutionContext $executionContext,
    ): ?string {
        if ($request->attributes->get('tabula.missing_serialized_models') === true) {
            return 'context_missing';
        }

        if (($executionContext->scopeToken !== null && $executionContext->scopeToken !== '')
            || $executionContext->scopeChain !== []
            || ($table->context()->scopeToken() !== null && $table->context()->scopeToken() !== '')
            || $table->context()->scopeChain() !== []) {
            return 'table_unauthorized';
        }

        return null;
    }

    private static function matchesTenantScope(
        ?string $recordTenantScope,
        Request $request,
        TableExecutionContext $executionContext,
        mixed $scopeResolver,
    ): bool {
        if (self::hasConfiguredScopeResolver($scopeResolver)) {
            return self::resolveTenantScope($request, $scopeResolver) === $recordTenantScope;
        }

        return $executionContext->tenantScope === $recordTenantScope;
    }
}
