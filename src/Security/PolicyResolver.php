<?php

declare(strict_types=1);

namespace Tabula\Security;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Columns\Column;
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

    /**
     * @param  Column<mixed>|null  $column
     */
    public static function authorizeInteraction(
        ComponentInteraction $interaction,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
        ?Column $column = null,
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

        if ($column !== null && $column->getComponent()->allowsRelationSave()) {
            $target = $column->getComponent()->resolveSaveRelationTarget($column);

            if ($target !== null) {
                $rootModelClass = $row instanceof Model
                    ? $row::class
                    : self::resolveModelClass($table)[0];
                $rootPolicy = self::resolvePolicyInstance($config, $rootModelClass);

                if ($rootPolicy !== null) {
                    if (method_exists($rootPolicy, 'before')) {
                        $before = self::invokePolicyBefore($rootPolicy, $request->user(), $ability);

                        if ($before === false) {
                            return false;
                        }
                    }

                    if (method_exists($rootPolicy, $ability) && ! self::allows($request, $config, $table, $ability, $row)) {
                        return false;
                    }

                    if (! method_exists($rootPolicy, $ability) && Gate::has($ability) && ! Gate::forUser($request->user())->allows($ability, $row)) {
                        return false;
                    }
                } elseif (Gate::has($ability) && ! Gate::forUser($request->user())->allows($ability, $row)) {
                    return false;
                }

                $related = Column::resolveRelatedModel($row, $target['relation'], throwOnInvalid: false);

                if ($related instanceof Model) {
                    return self::allowsRelatedModel($request, $config, $ability, $related, $rootModelClass);
                }

                if ($related === null && $column->getComponent()->shouldCreateRelationIfMissing() && $row instanceof Model) {
                    $segments = explode('.', $target['relation']);
                    $current = $row;
                    $missingHopClasses = [];
                    $allMissingAreSingleCreatable = true;
                    $reachedMissing = false;

                    foreach ($segments as $segment) {
                        if (! $current instanceof Model || ! Column::isSafeRelationMethod($current, $segment)) {
                            $allMissingAreSingleCreatable = false;

                            break;
                        }

                        if (! $reachedMissing) {
                            try {
                                $next = $current->getRelationValue($segment);
                            } catch (Throwable) {
                                $allMissingAreSingleCreatable = false;

                                break;
                            }

                            if ($next instanceof Model && $next->exists) {
                                $current = $next;

                                continue;
                            }

                            $reachedMissing = true;
                        }

                        try {
                            $hopRelation = Relation::noConstraints(static fn (): mixed => $current->{$segment}());
                        } catch (Throwable) {
                            $allMissingAreSingleCreatable = false;

                            break;
                        }

                        if (! ($hopRelation instanceof HasOne || $hopRelation instanceof MorphOne)) {
                            $allMissingAreSingleCreatable = false;

                            break;
                        }

                        $hopModel = $hopRelation->getRelated();
                        $missingHopClasses[] = $hopModel::class;
                        $current = $hopModel;
                    }

                    if ($allMissingAreSingleCreatable && $missingHopClasses !== []) {
                        if (! self::allows($request, $config, $table, $ability, $row)) {
                            return false;
                        }

                        foreach ($missingHopClasses as $hopModelClass) {
                            if (! self::allowsRelatedModelClass($request, $config, 'create', $hopModelClass, $rootModelClass)) {
                                return false;
                            }
                        }

                        return true;
                    }
                }

                return self::allows($request, $config, $table, $ability, $row);
            }
        }

        return self::allows($request, $config, $table, $ability, $row);
    }

    public static function allowsRelatedModel(
        Request $request,
        TableConfig $config,
        string $ability,
        Model $related,
        ?string $rootModelClass = null,
    ): bool {
        if (! $config->usesPolicy()) {
            return true;
        }

        $explicitPolicyClass = $config->getPolicyClass();
        $policyClass = is_string($explicitPolicyClass) && $explicitPolicyClass !== '' ? $explicitPolicyClass : '';
        $rootClassKey = $rootModelClass ?? '';
        $user = $request->user();
        $userId = $user !== null && method_exists($user, 'getAuthIdentifier')
            ? (string) $user->getAuthIdentifier()
            : 'guest';
        $relatedId = $related::class.':'.(string) ($related->getKey() ?? spl_object_id($related));
        $cacheKey = "related|{$policyClass}|{$rootClassKey}|{$userId}|{$ability}|{$relatedId}";

        self::$memo ??= new WeakMap;
        $bucket = self::$memo[$request] ?? [];

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $allowed = self::evaluateRelatedModelAbility($request, $config, $ability, $related, $rootModelClass);
        $bucket[$cacheKey] = $allowed;
        self::$memo[$request] = $bucket;

        return $allowed;
    }

    public static function allowsRelatedModelClass(
        Request $request,
        TableConfig $config,
        string $ability,
        string $relatedClass,
        ?string $rootModelClass = null,
    ): bool {
        if (! $config->usesPolicy()) {
            return true;
        }

        $explicitPolicyClass = $config->getPolicyClass();
        $policyClass = is_string($explicitPolicyClass) && $explicitPolicyClass !== '' ? $explicitPolicyClass : '';
        $rootClassKey = $rootModelClass ?? '';
        $user = $request->user();
        $userId = $user !== null && method_exists($user, 'getAuthIdentifier')
            ? (string) $user->getAuthIdentifier()
            : 'guest';
        $cacheKey = "related_class|{$policyClass}|{$rootClassKey}|{$userId}|{$ability}|{$relatedClass}";

        self::$memo ??= new WeakMap;
        $bucket = self::$memo[$request] ?? [];

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $allowed = self::evaluateRelatedModelClassAbility($request, $config, $ability, $relatedClass, $rootModelClass);
        $bucket[$cacheKey] = $allowed;
        self::$memo[$request] = $bucket;

        return $allowed;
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
            return self::evaluatePolicyObject($request, $policy, $model, $modelClass, $ability);
        }

        return Gate::forUser($user)->allows($ability, $target);
    }

    private static function evaluateRelatedModelAbility(
        Request $request,
        TableConfig $config,
        string $ability,
        Model $related,
        ?string $rootModelClass = null,
    ): bool {
        if ($rootModelClass !== null && $rootModelClass !== '' && $related::class === $rootModelClass) {
            $policy = self::resolvePolicyInstance($config, $related::class);

            if ($policy !== null) {
                return self::evaluatePolicyObject($request, $policy, $related, $related::class, $ability);
            }

            return Gate::forUser($request->user())->allows($ability, $related);
        }

        $relatedPolicy = Gate::getPolicyFor($related::class);

        if (is_object($relatedPolicy)) {
            return self::evaluatePolicyObject($request, $relatedPolicy, $related, $related::class, $ability);
        }

        $explicitClass = $config->getPolicyClass();

        if (is_string($explicitClass) && $explicitClass !== '') {
            $explicitPolicy = Container::getInstance()->make($explicitClass);

            if (is_object($explicitPolicy) && method_exists($explicitPolicy, $ability) && self::policyMethodAcceptsModel($explicitPolicy, $ability, $related)) {
                return self::evaluatePolicyObject($request, $explicitPolicy, $related, $related::class, $ability);
            }
        }

        return Gate::forUser($request->user())->allows($ability, $related);
    }

    private static function evaluateRelatedModelClassAbility(
        Request $request,
        TableConfig $config,
        string $ability,
        string $relatedClass,
        ?string $rootModelClass = null,
    ): bool {
        if ($rootModelClass !== null && $rootModelClass !== '' && $relatedClass === $rootModelClass) {
            $policy = self::resolvePolicyInstance($config, $relatedClass);

            if ($policy !== null) {
                return self::evaluatePolicyObject($request, $policy, null, $relatedClass, $ability);
            }

            return Gate::forUser($request->user())->allows($ability, $relatedClass);
        }

        $relatedPolicy = Gate::getPolicyFor($relatedClass);

        if (is_object($relatedPolicy)) {
            return self::evaluatePolicyObject($request, $relatedPolicy, null, $relatedClass, $ability);
        }

        return Gate::forUser($request->user())->allows($ability, $relatedClass);
    }

    private static function evaluatePolicyObject(
        Request $request,
        object $policy,
        mixed $model,
        ?string $modelClass,
        string $ability,
    ): bool {
        $user = $request->user();
        $target = $model ?? $modelClass;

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

    private static function policyMethodAcceptsModel(object $policy, string $ability, Model $model): bool
    {
        $ref = new ReflectionMethod($policy, $ability);
        $params = $ref->getParameters();

        if (count($params) < 2) {
            return false;
        }

        return self::reflectionTypeAcceptsModel($params[1]->getType(), $model);
    }

    private static function reflectionTypeAcceptsModel(?ReflectionType $type, Model $model): bool
    {
        if ($type === null) {
            return false;
        }

        if ($type instanceof ReflectionNamedType) {
            if ($type->isBuiltin()) {
                return false;
            }

            $typeName = $type->getName();

            if ($typeName === Model::class || ! class_exists($typeName) || ! is_subclass_of($typeName, Model::class)) {
                return false;
            }

            if ((new ReflectionClass($typeName))->isAbstract()) {
                return false;
            }

            return is_a($model, $typeName);
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if (self::reflectionTypeAcceptsModel($member, $model)) {
                    return true;
                }
            }

            return false;
        }

        return false;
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
