<?php

declare(strict_types=1);

namespace Tabula\Security;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use ReflectionMethod;
use ReflectionNamedType;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ExpandableRow;
use Tabula\Exports\ExportConfig;
use Tabula\Imports\ImportConfig;
use Tabula\TableConfig;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\KanbanView;
use Throwable;
use WeakMap;

/**
 * Automatic Laravel Policy resolver with WeakMap per-request memoization and explicit authorize() precedence.
 */
final class PolicyResolver
{
    /** @var WeakMap<Request, array<string, bool>>|null */
    private static ?WeakMap $memo = null;

    public static function authorizeTable(AbstractTable $table, TableConfig $config, Request $request): bool
    {
        if (self::hasOverriddenTableAuthorize($table)) {
            return $table->authorize($request);
        }

        if ($config->usesPolicy()) {
            return self::allows($request, $config, $table, 'viewAny');
        }

        return $table->authorize($request);
    }

    public static function hasOverriddenTableAuthorize(AbstractTable $table): bool
    {
        $method = new ReflectionMethod($table, 'authorize');

        return $method->getDeclaringClass()->getName() !== AbstractTable::class;
    }

    public static function authorizeActionForSchema(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if (! $action->isAuthorizedForSchema($request)) {
            return false;
        }

        if ($action->hasExplicitAuthorize() || ! $config->usesPolicy()) {
            return true;
        }

        $ability = $action->getPolicyAbility();

        if ($ability === null) {
            return true;
        }

        if (in_array($ability, ['view', 'update', 'delete', 'restore', 'forceDelete'], true)) {
            return self::allowsSchemaLevel($request, $config, $table, $ability);
        }

        return self::allows($request, $config, $table, $ability);
    }

    public static function authorizeAction(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
    ): bool {
        if (! $action->isAuthorized($request, $row)) {
            return false;
        }

        if ($action->hasExplicitAuthorize() || ! $config->usesPolicy()) {
            return true;
        }

        $ability = $action->getPolicyAbility();

        if ($ability === null) {
            return true;
        }

        if ($row === null && in_array($ability, ['view', 'update', 'delete', 'restore', 'forceDelete'], true)) {
            return self::allowsSchemaLevel($request, $config, $table, $ability);
        }

        return self::allows($request, $config, $table, $ability, $row);
    }

    public static function authorizeInteraction(
        ComponentInteraction $interaction,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
    ): bool {
        if (! $interaction->isAuthorized($request, $row)) {
            return false;
        }

        if ($interaction->hasExplicitAuthorize() || ! $config->usesPolicy()) {
            return true;
        }

        $ability = $interaction->getPolicyAbility();

        if ($ability === null) {
            return true;
        }

        return self::allows($request, $config, $table, $ability, $row);
    }

    public static function authorizeExpandableRow(
        ExpandableRow $rowComponent,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
    ): bool {
        if (! $rowComponent->isExpandableFor($row, $request)) {
            return false;
        }

        if ($rowComponent->hasExplicitAuthorize() || ! $config->usesPolicy()) {
            return true;
        }

        return self::allows($request, $config, $table, 'view', $row);
    }

    public static function authorizeQuickCreate(
        QuickCreateConfig $quickCreate,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if ($quickCreate->hasExplicitAuthorize()) {
            return $quickCreate->isAuthorized($request);
        }

        if ($config->usesPolicy()) {
            return self::allows($request, $config, $table, 'create');
        }

        return $quickCreate->isAuthorized($request);
    }

    public static function authorizeExport(
        ExportConfig $exportConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if ($exportConfig->hasExplicitAuthorize()) {
            return $exportConfig->isAuthorized($request);
        }

        if ($config->usesPolicy()) {
            return self::allows($request, $config, $table, 'export');
        }

        return $exportConfig->isAuthorized($request);
    }

    public static function authorizeImport(
        ImportConfig $importConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if ($importConfig->hasExplicitAuthorize()) {
            return $importConfig->isAuthorized($request);
        }

        if ($config->usesPolicy()) {
            return self::allows($request, $config, $table, 'import');
        }

        return $importConfig->isAuthorized($request);
    }

    public static function authorizeReorder(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        $auth = $config->getReorderAuthorize();

        if ($auth !== null) {
            return (bool) $auth($request);
        }

        if ($config->usesPolicy()) {
            return self::allowsSchemaLevel($request, $config, $table, 'update');
        }

        return true;
    }

    public static function authorizeKanbanMoveForSchema(
        KanbanView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if (! $view->isMoveAuthorized($request)) {
            return false;
        }

        if ($view->hasExplicitAuthorizeMove() || ! $config->usesPolicy()) {
            return true;
        }

        return self::allowsSchemaLevel($request, $config, $table, 'update');
    }

    public static function authorizeKanbanMove(
        KanbanView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
    ): bool {
        if (! $view->isMoveAuthorized($request, $row)) {
            return false;
        }

        if ($view->hasExplicitAuthorizeMove() || ! $config->usesPolicy()) {
            return true;
        }

        return self::allows($request, $config, $table, 'update', $row);
    }

    public static function authorizeCalendarRescheduleForSchema(
        CalendarView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if (! $view->isRescheduleAuthorized($request)) {
            return false;
        }

        if ($view->hasExplicitAuthorizeReschedule() || ! $config->usesPolicy()) {
            return true;
        }

        return self::allowsSchemaLevel($request, $config, $table, 'update');
    }

    public static function authorizeCalendarReschedule(
        CalendarView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
    ): bool {
        if (! $view->isRescheduleAuthorized($request, $row)) {
            return false;
        }

        if ($view->hasExplicitAuthorizeReschedule() || ! $config->usesPolicy()) {
            return true;
        }

        return self::allows($request, $config, $table, 'update', $row);
    }

    public static function allows(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $ability,
        mixed $model = null,
    ): bool {
        if (! $config->usesPolicy()) {
            return true;
        }

        if ($model instanceof Model) {
            $modelClass = $model::class;
        } else {
            [$modelClass, $failed] = self::resolveModelClass($table);

            if ($failed) {
                return false;
            }
        }

        $explicitPolicyClass = $config->getPolicyClass();
        $hasExplicitPolicy = is_string($explicitPolicyClass) && $explicitPolicyClass !== '';

        if ($modelClass === null && ! $hasExplicitPolicy) {
            return false;
        }

        $targetId = match (true) {
            $model instanceof Model => $model::class.':'.(string) ($model->getKey() ?? spl_object_id($model)),
            is_object($model) => $model::class.':'.spl_object_id($model),
            $model !== null => 'val:'.hash('sha256', (string) json_encode($model, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)),
            default => (string) ($modelClass ?? $explicitPolicyClass),
        };

        $policyClass = $hasExplicitPolicy ? $explicitPolicyClass : '';
        $user = $request->user();
        $userId = $user !== null && method_exists($user, 'getAuthIdentifier')
            ? (string) $user->getAuthIdentifier()
            : 'guest';

        $cacheKey = "{$policyClass}|{$userId}|{$ability}|{$targetId}";

        self::$memo ??= new WeakMap;
        $bucket = self::$memo[$request] ?? [];

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $allowed = self::evaluateAbility($request, $config, $modelClass, $ability, $model);
        $bucket[$cacheKey] = $allowed;
        self::$memo[$request] = $bucket;

        return $allowed;
    }

    private static function allowsSchemaLevel(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $ability,
    ): bool {
        [$modelClass, $failed] = self::resolveModelClass($table);

        if ($failed) {
            return false;
        }

        $policy = self::resolvePolicyInstance($config, $modelClass);

        if ($modelClass === null && $policy === null) {
            return false;
        }

        if ($policy !== null && method_exists($policy, $ability)) {
            $ref = new ReflectionMethod($policy, $ability);

            if ($ref->getNumberOfRequiredParameters() >= 2) {
                if (method_exists($policy, 'before')) {
                    $before = self::invokePolicyBefore($policy, $request->user(), $ability);

                    if (is_bool($before)) {
                        return $before;
                    }
                }

                return true;
            }
        }

        return self::allows($request, $config, $table, $ability);
    }

    private static function evaluateAbility(
        Request $request,
        TableConfig $config,
        ?string $modelClass,
        string $ability,
        mixed $model,
    ): bool {
        $user = $request->user();
        $policy = self::resolvePolicyInstance($config, $modelClass);
        $target = $model ?? $modelClass;

        if ($policy !== null) {
            if (method_exists($policy, 'before')) {
                $before = self::invokePolicyBefore($policy, $user, $ability);

                if (is_bool($before)) {
                    return $before;
                }
            }

            if (! method_exists($policy, $ability)) {
                if (in_array($ability, ['export', 'import'], true)) {
                    return Gate::has($ability)
                        ? Gate::forUser($user)->allows($ability, $target)
                        : true;
                }

                return Gate::has($ability) && Gate::forUser($user)->allows($ability, $target);
            }

            return self::invokePolicyMethod($policy, $ability, $user, $model, $modelClass);
        }

        return Gate::forUser($user)->allows($ability, $target);
    }

    private static function resolvePolicyInstance(TableConfig $config, ?string $modelClass): ?object
    {
        $explicitClass = $config->getPolicyClass();

        if ($explicitClass !== null && $explicitClass !== '') {
            return Container::getInstance()->make($explicitClass);
        }

        if ($modelClass === null) {
            return null;
        }

        $policy = Gate::getPolicyFor($modelClass);

        return is_object($policy) ? $policy : null;
    }

    private static function invokePolicyBefore(object $policy, mixed $user, string $ability): mixed
    {
        $ref = new ReflectionMethod($policy, 'before');
        $params = $ref->getParameters();

        if ($params !== [] && $user === null && ! $params[0]->allowsNull()) {
            return null;
        }

        return $policy->before($user, $ability);
    }

    private static function invokePolicyMethod(
        object $policy,
        string $ability,
        mixed $user,
        mixed $model,
        ?string $modelClass,
    ): bool {
        $ref = new ReflectionMethod($policy, $ability);
        $params = $ref->getParameters();

        if ($params === []) {
            return (bool) $policy->{$ability}();
        }

        if ($user === null && ! $params[0]->allowsNull()) {
            return false;
        }

        if (count($params) >= 2) {
            $paramType = $params[1]->getType();
            $isClassParam = $paramType instanceof ReflectionNamedType && ! $paramType->isBuiltin();

            if ($model === null && $isClassParam) {
                if (! $params[1]->allowsNull()) {
                    return false;
                }

                $arg2 = null;
            } else {
                $arg2 = $model ?? $modelClass;

                if ($arg2 === null && ! $params[1]->allowsNull()) {
                    return false;
                }
            }

            return (bool) $policy->{$ability}($user, $arg2);
        }

        return (bool) $policy->{$ability}($user);
    }

    /**
     * @return array{0: ?string, 1: bool}
     */
    private static function resolveModelClass(AbstractTable $table): array
    {
        if ($table->dataSource() !== null) {
            return [null, false];
        }

        try {
            return [$table->query()->getModel()::class, false];
        } catch (Throwable) {
            return [null, true];
        }
    }
}
