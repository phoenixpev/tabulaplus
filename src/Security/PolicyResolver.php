<?php

declare(strict_types=1);

namespace Tabula\Security;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response as AccessResponse;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Tabula\AbstractTable;
use Tabula\Actions\Action;
use Tabula\Actions\ArtisanAction;
use Tabula\Actions\BulkAction;
use Tabula\Actions\Merge\DuplicateDisposition;
use Tabula\Actions\MergeRecordsAction;
use Tabula\Actions\QuickCreateConfig;
use Tabula\Actions\TransitionAction;
use Tabula\Ai\AiCompareRowsSettingsResolver;
use Tabula\Ai\AiConfig;
use Tabula\Ai\Bridges\AiApprovalBridge;
use Tabula\Ai\ConditionalFormattingBridge;
use Tabula\Ai\Formulas\AiFormulaBridge;
use Tabula\Ai\Prompts\AiPromptLibraryManager;
use Tabula\Ai\Prompts\AiPromptTemplateData;
use Tabula\Alerts\AlertConfig;
use Tabula\Attachments\AttachmentRecord;
use Tabula\Automations\RowTriggers\RowTriggerConfig;
use Tabula\Columns\Column;
use Tabula\Comments\CommentsConfig;
use Tabula\Comments\DTO\CommentData;
use Tabula\Components\Cells\AttachmentCell;
use Tabula\Components\ComponentInteraction;
use Tabula\Components\ExpandableRow;
use Tabula\Exports\ExportConfig;
use Tabula\Exports\ScheduledReportConfig;
use Tabula\FrozenSnapshots\DTO\FrozenSnapshotRecord;
use Tabula\FrozenSnapshots\FrozenSnapshotConfig;
use Tabula\History\ChangeHistoryConfig;
use Tabula\Hygiene\DataHygieneConfig;
use Tabula\Hygiene\DuplicateDetectionConfig;
use Tabula\Imports\ImportConfig;
use Tabula\Imports\Profiles\ImportMappingProfileManager;
use Tabula\Imports\Profiles\Stores\DatabaseImportMappingProfileStore;
use Tabula\Portals\PartnerPortalConfig;
use Tabula\Portals\PartnerPortalContext;
use Tabula\Portals\PartnerPortalScopeEnforcer;
use Tabula\Security\BreakGlass\BreakGlassRevealConfig;
use Tabula\Support\ContainerConfig;
use Tabula\TableConfig;
use Tabula\Views\Modes\CalendarView;
use Tabula\Views\Modes\GanttView;
use Tabula\Views\Modes\KanbanView;
use Tabula\Views\Modes\TreeGridView;
use Throwable;
use WeakMap;

/**
 * Automatic Laravel Policy resolver with WeakMap per-request memoization and explicit authorize() precedence.
 */
final class PolicyResolver
{
    /** @var WeakMap<Request, array<string, array{allowed: bool, message: ?string}>>|null */
    private static ?WeakMap $inspectMemo = null;

    /** @var WeakMap<Request, ?string>|null */
    private static ?WeakMap $lastDenialMessages = null;

    private static int $denialScopeDepth = 0;

    /** @var array<class-string<AbstractTable<mixed>>, bool> */
    private static array $overriddenAuthorizeCache = [];

    /**
     * @var array<string, array{
     *     exists: bool,
     *     paramCount: int,
     *     requiredParams: int,
     *     firstAllowsNull: bool,
     *     secondAllowsNull: bool,
     *     secondIsClassParam: bool,
     *     secondIsBuiltinString: bool,
     *     acceptedModelClasses: list<class-string<Model>>,
     * }>
     */
    private static array $policyMethodMeta = [];

    /** @var array<class-string, array{exists: bool, firstAllowsNull: bool}> */
    private static array $policyBeforeMeta = [];

    /** @var WeakMap<Request, array<string, ?object>>|null */
    private static ?WeakMap $policyInstanceCache = null;

    /** @var WeakMap<AbstractTable<mixed>, array{0: ?string, 1: bool}>|null */
    private static ?WeakMap $modelClassCache = null;

    public static function authorizeTable(AbstractTable $table, TableConfig $config, Request $request): bool
    {
        return self::inspectTable($table, $config, $request)['allowed'];
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    public static function inspectTable(AbstractTable $table, TableConfig $config, Request $request): array
    {
        return self::withDenialScope($request, static function () use ($table, $config, $request): array {
            if (self::hasOverriddenTableAuthorize($table)) {
                return self::evaluateTableAuthorize($table, $request);
            }

            if ($config->usesPolicy()) {
                return self::inspectAbilityForRequest($request, $config, $table, 'viewAny');
            }

            return self::evaluateTableAuthorize($table, $request);
        });
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function evaluateTableAuthorize(AbstractTable $table, Request $request): array
    {
        try {
            $allowed = $table->authorize($request);
        } catch (AuthorizationException $e) {
            $message = trim($e->getMessage());
            $result = ['allowed' => false, 'message' => $message !== '' ? $message : null];
            self::recordAccessResult($request, $result);

            return $result;
        }

        return ['allowed' => $allowed, 'message' => $allowed ? null : self::peekLastDenialMessage($request)];
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    public static function inspectAbilityForRequest(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $ability,
        mixed $model = null,
    ): array {
        return self::withDenialScope($request, static function () use ($request, $config, $table, $ability, $model): array {
            $result = self::inspectAbility($request, $config, $table, $ability, $model);
            self::recordAccessResult($request, $result);

            return $result;
        });
    }

    public static function consumeLastDenialMessage(?Request $request = null): ?string
    {
        if ($request === null || self::$lastDenialMessages === null) {
            return null;
        }

        $message = self::$lastDenialMessages[$request] ?? null;
        unset(self::$lastDenialMessages[$request]);

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }

    private static function peekLastDenialMessage(Request $request): ?string
    {
        if (self::$lastDenialMessages === null) {
            return null;
        }

        $message = self::$lastDenialMessages[$request] ?? null;

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }

    private static function clearLastDenialMessage(Request $request): void
    {
        if (self::$lastDenialMessages !== null) {
            unset(self::$lastDenialMessages[$request]);
        }
    }

    /**
     * @param  array{allowed: bool, message: ?string}  $result
     */
    private static function recordAccessResult(Request $request, array $result): bool
    {
        self::$lastDenialMessages ??= new WeakMap;

        if ($result['allowed']) {
            unset(self::$lastDenialMessages[$request]);

            return true;
        }

        self::$lastDenialMessages[$request] = $result['message'];

        return false;
    }

    /**
     * Evaluate multiple authorization checks as one logical decision so an earlier
     * custom denial reason is preserved if fallback checks return boolean false.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function withinCombinedDenialScope(Request $request, Closure $callback): mixed
    {
        return self::withDenialScope($request, $callback);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private static function withDenialScope(Request $request, Closure $callback): mixed
    {
        self::$denialScopeDepth++;
        $isTopLevel = self::$denialScopeDepth === 1;
        $savedMessage = $isTopLevel ? null : self::peekLastDenialMessage($request);

        if ($isTopLevel) {
            self::clearLastDenialMessage($request);
        }

        try {
            $result = $callback();
            $allowed = is_array($result) ? (bool) ($result['allowed'] ?? false) : (bool) $result;

            if ($allowed) {
                self::clearLastDenialMessage($request);
            } elseif (! $isTopLevel && $savedMessage !== null) {
                self::$lastDenialMessages ??= new WeakMap;
                self::$lastDenialMessages[$request] = $savedMessage;
            }

            return $result;
        } finally {
            self::$denialScopeDepth = max(0, self::$denialScopeDepth - 1);
        }
    }

    /**
     * @param  Closure(): array{allowed: bool, message: ?string}  $evaluator
     * @return array{allowed: bool, message: ?string}
     */
    private static function memoizedInspect(Request $request, string $cacheKey, Closure $evaluator): array
    {
        self::$inspectMemo ??= new WeakMap;
        $bucket = self::$inspectMemo[$request] ?? [];

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $result = $evaluator();
        $bucket = self::$inspectMemo[$request] ?? [];
        $bucket[$cacheKey] = $result;
        self::$inspectMemo[$request] = $bucket;

        return $result;
    }

    public static function hasOverriddenTableAuthorize(AbstractTable $table): bool
    {
        $class = $table::class;

        return self::$overriddenAuthorizeCache[$class]
            ??= (new ReflectionMethod($class, 'authorize'))->getDeclaringClass()->getName() !== AbstractTable::class;
    }

    public static function authorizeActionForSchema(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($action, $table, $config, $request): bool {
            $portal = PartnerPortalContext::fromRequest($request);

            if ($portal !== null && ! self::authorizePortalAction($portal, $action, null, $request)) {
                return false;
            }

            if (! $action->isAuthorizedForSchema($request)) {
                return false;
            }

            if ($action->hasExplicitAuthorize() || ! $config->usesPolicy()) {
                return true;
            }

            $ability = $action->getPolicyAbility();

            if ($ability === null) {
                if ($action instanceof MergeRecordsAction) {
                    return self::authorizeMergeSchemaLevel($action, $table, $config, $request);
                }

                return true;
            }

            if ($action instanceof MergeRecordsAction || in_array($ability, ['view', 'update', 'delete', 'restore', 'forceDelete'], true)) {
                return self::allowsSchemaLevel($request, $config, $table, $ability);
            }

            return self::allows($request, $config, $table, $ability);
        });
    }

    public static function authorizeAction(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($action, $table, $config, $request, $row): bool {
            $portal = PartnerPortalContext::fromRequest($request);

            if ($portal !== null && ! self::authorizePortalAction($portal, $action, $row, $request)) {
                return false;
            }

            if (! $action->isAuthorized($request, $row)) {
                return false;
            }

            if ($action->hasExplicitAuthorize() || ! $config->usesPolicy()) {
                return true;
            }

            $ability = $action->getPolicyAbility();

            if ($ability === null) {
                if ($action instanceof MergeRecordsAction) {
                    if ($row === null) {
                        return self::authorizeMergeSchemaLevel($action, $table, $config, $request);
                    }

                    $dupAbility = self::mergeDuplicatePolicyAbility($action);

                    return self::allows($request, $config, $table, 'update', $row)
                        || ($dupAbility !== 'update' && self::allows($request, $config, $table, $dupAbility, $row));
                }

                return true;
            }

            if ($row === null && ($action instanceof MergeRecordsAction || in_array($ability, ['view', 'update', 'delete', 'restore', 'forceDelete'], true))) {
                return self::allowsSchemaLevel($request, $config, $table, $ability);
            }

            return self::allows($request, $config, $table, $ability, $row);
        });
    }

    public static function hasRowScopedActionPolicy(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if ($action->hasExplicitAuthorize() || ! $config->usesPolicy()) {
            return false;
        }

        $ability = $action->getPolicyAbility();

        if ($ability === null) {
            return false;
        }

        [$modelClass, $failed] = self::resolveModelClass($table);

        if ($failed) {
            return false;
        }

        $policy = self::resolvePolicyInstance($request, $config, $modelClass);

        if ($policy !== null) {
            if (self::resolvePolicyBeforeMeta($policy::class)['exists']) {
                $before = self::invokePolicyBefore($policy, $request->user(), $ability);

                if (is_bool($before)) {
                    return false;
                }
            }

            $meta = self::resolvePolicyMethodMeta($policy::class, $ability);

            if ($meta['exists']) {
                return $meta['paramCount'] >= 2;
            }

            return Gate::has($ability);
        }

        return Gate::has($ability);
    }

    public static function mergeDuplicatePolicyAbility(MergeRecordsAction $action): string
    {
        return match ($action->getDisposition()) {
            DuplicateDisposition::SoftDelete, DuplicateDisposition::Delete => 'delete',
            DuplicateDisposition::Archive, DuplicateDisposition::Custom => 'update',
        };
    }

    private static function authorizeMergeSchemaLevel(
        MergeRecordsAction $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::recordAccessResult($request, self::inspectMergeSchemaLevel($action, $table, $config, $request));
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectMergeSchemaLevel(
        MergeRecordsAction $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): array {
        $updateCheck = self::inspectSchemaLevel($request, $config, $table, 'update');

        if (! $updateCheck['allowed']) {
            return $updateCheck;
        }

        $dupAbility = self::mergeDuplicatePolicyAbility($action);

        if ($dupAbility !== 'update') {
            return self::inspectSchemaLevel($request, $config, $table, $dupAbility);
        }

        return ['allowed' => true, 'message' => null];
    }

    /**
     * Evaluate action authorization and capture any Laravel Gate Response::deny() message.
     *
     * @return array{allowed: bool, message: ?string}
     */
    public static function inspectActionAuthorization(
        Action $action,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
        bool $skipTransitionFromStates = false,
        bool $skipAuthorizeMany = false,
    ): array {
        return self::withDenialScope($request, static function () use (
            $action,
            $table,
            $config,
            $request,
            $row,
            $skipTransitionFromStates,
            $skipAuthorizeMany,
        ): array {
            $portal = PartnerPortalContext::fromRequest($request);

            if ($portal !== null && ! self::authorizePortalAction($portal, $action, $row, $request)) {
                return ['allowed' => false, 'message' => null];
            }

            if ($skipAuthorizeMany) {
                $hasBoolAuthorize = (bool) Closure::bind(
                    fn (): bool => is_bool($this->authorize),
                    $action,
                    Action::class,
                )();

                if ($hasBoolAuthorize) {
                    $boolAuthorize = (bool) Closure::bind(
                        fn (): bool => (bool) $this->authorize,
                        $action,
                        Action::class,
                    )();

                    if (! $boolAuthorize) {
                        $actionAuthorized = false;
                    } elseif ($row !== null && ! $skipTransitionFromStates && $action instanceof TransitionAction) {
                        $actionAuthorized = (bool) Closure::bind(
                            fn (mixed $item): bool => $this->rowInFromStates($item),
                            $action,
                            TransitionAction::class,
                        )($row);
                    } else {
                        $actionAuthorized = true;
                    }
                } else {
                    $actionAuthorized = $skipTransitionFromStates && $action instanceof TransitionAction
                        ? (bool) Closure::bind(
                            fn (Request $req, mixed $item): bool => parent::isAuthorized($req, $item),
                            $action,
                            TransitionAction::class,
                        )($request, $row)
                        : $action->isAuthorized($request, $row);
                }
            } else {
                $actionAuthorized = $skipTransitionFromStates && $action instanceof TransitionAction
                    ? (bool) Closure::bind(
                        fn (Request $req, mixed $item): bool => parent::isAuthorized($req, $item),
                        $action,
                        TransitionAction::class,
                    )($request, $row)
                    : $action->isAuthorized($request, $row);
            }

            if (! $actionAuthorized) {
                return ['allowed' => false, 'message' => null];
            }

            if ($action->hasExplicitAuthorize() || ! $config->usesPolicy()) {
                return ['allowed' => true, 'message' => null];
            }

            $ability = $action->getPolicyAbility();

            if ($ability === null) {
                if ($action instanceof MergeRecordsAction) {
                    if ($row === null) {
                        $result = self::inspectMergeSchemaLevel($action, $table, $config, $request);
                        self::recordAccessResult($request, $result);

                        return $result;
                    }

                    $dupAbility = self::mergeDuplicatePolicyAbility($action);
                    $updateCheck = self::inspectAbility($request, $config, $table, 'update', $row);

                    if ($updateCheck['allowed']) {
                        self::recordAccessResult($request, $updateCheck);

                        return $updateCheck;
                    }

                    if ($dupAbility !== 'update') {
                        $dupCheck = self::inspectAbility($request, $config, $table, $dupAbility, $row);
                        $result = $dupCheck['allowed']
                            ? $dupCheck
                            : [
                                'allowed' => false,
                                'message' => $updateCheck['message'] ?? $dupCheck['message'],
                            ];
                    } else {
                        $result = $updateCheck;
                    }

                    self::recordAccessResult($request, $result);

                    return $result;
                }

                return ['allowed' => true, 'message' => null];
            }

            if ($row === null && ($action instanceof MergeRecordsAction || in_array($ability, ['view', 'update', 'delete', 'restore', 'forceDelete'], true))) {
                $result = self::inspectSchemaLevel($request, $config, $table, $ability);
                self::recordAccessResult($request, $result);

                return $result;
            }

            $result = self::inspectAbility($request, $config, $table, $ability, $row);
            self::recordAccessResult($request, $result);

            return $result;
        });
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
        return self::withDenialScope($request, static function () use ($interaction, $table, $config, $request, $row, $column): bool {
            $portal = PartnerPortalContext::fromRequest($request);

            if ($portal !== null && ($column === null || ! self::authorizePortalColumnEdit($portal, $column->getKey(), $row, $request))) {
                return false;
            }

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
                    $rootPolicy = self::resolvePolicyInstance($request, $config, $rootModelClass);

                    if ($rootPolicy !== null) {
                        if (self::resolvePolicyBeforeMeta($rootPolicy::class)['exists']) {
                            $before = self::invokePolicyBefore($rootPolicy, $request->user(), $ability);

                            if ($before === false) {
                                return false;
                            }

                            if ($before instanceof AccessResponse && $before->denied()) {
                                return self::recordAccessResult($request, self::normalizeAccessResponse($before));
                            }
                        }

                        $abilityExists = self::resolvePolicyMethodMeta($rootPolicy::class, $ability)['exists'];

                        if ($abilityExists && ! self::allows($request, $config, $table, $ability, $row)) {
                            return false;
                        }

                        if (! $abilityExists && Gate::has($ability) && ! self::recordAccessResult($request, self::inspectGateAbility($request->user(), $ability, $row))) {
                            return false;
                        }
                    } elseif (Gate::has($ability) && ! self::recordAccessResult($request, self::inspectGateAbility($request->user(), $ability, $row))) {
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
        });
    }

    /**
     * Evaluate double-opt-in break-glass authorization at schema level (memoized per Request with column key).
     *
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     */
    public static function authorizeBreakGlassRevealForSchema(
        BreakGlassRevealConfig $breakGlass,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        Column $column,
    ): bool {
        return self::withDenialScope($request, static function () use ($breakGlass, $table, $config, $request, $column): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($breakGlass->hasExplicitAuthorize()) {
                return $breakGlass->isAuthorizedForSchema($request, $column);
            }

            if (! $config->usesPolicy()) {
                return false;
            }

            $ability = $breakGlass->getPolicyAbility();
            $columnKey = $column->getKey();
            $explicitPolicyClass = $config->getPolicyClass();
            $policyClass = is_string($explicitPolicyClass) && $explicitPolicyClass !== '' ? $explicitPolicyClass : '';
            $user = $request->user();
            $userId = $user !== null && method_exists($user, 'getAuthIdentifier')
                ? (string) $user->getAuthIdentifier()
                : 'guest';
            $tableClass = $table::class;
            $cacheKey = "bg_schema|{$policyClass}|{$userId}|{$ability}|{$columnKey}|{$tableClass}";

            $result = self::memoizedInspect(
                $request,
                $cacheKey,
                static fn (): array => self::inspectBreakGlassSchemaPolicy($request, $config, $table, $ability, $columnKey),
            );

            return self::recordAccessResult($request, $result);
        });
    }

    /**
     * Evaluate double-opt-in break-glass authorization for a row and column (memoized per Request with column key).
     *
     * @param  AbstractTable<mixed>  $table
     * @param  Column<mixed>  $column
     */
    public static function authorizeBreakGlassReveal(
        BreakGlassRevealConfig $breakGlass,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
        Column $column,
    ): bool {
        return self::withDenialScope($request, static function () use ($breakGlass, $table, $config, $request, $row, $column): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($breakGlass->hasExplicitAuthorize()) {
                return $breakGlass->isAuthorized($request, $row, $column);
            }

            if (! $config->usesPolicy()) {
                return false;
            }

            $ability = $breakGlass->getPolicyAbility();
            $columnKey = $column->getKey();
            $explicitPolicyClass = $config->getPolicyClass();
            $policyClass = is_string($explicitPolicyClass) && $explicitPolicyClass !== '' ? $explicitPolicyClass : '';
            $user = $request->user();
            $userId = $user !== null && method_exists($user, 'getAuthIdentifier')
                ? (string) $user->getAuthIdentifier()
                : 'guest';
            $targetId = match (true) {
                $row instanceof Model => $row::class.':'.(string) ($row->getKey() ?? spl_object_id($row)),
                is_object($row) => $row::class.':'.spl_object_id($row),
                $row !== null => 'val:'.hash('sha256', (string) json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)),
                default => $table::class,
            };
            $cacheKey = "bg|{$policyClass}|{$userId}|{$ability}|{$columnKey}|{$targetId}";

            $result = self::memoizedInspect(
                $request,
                $cacheKey,
                static fn (): array => self::inspectBreakGlassRowPolicy($request, $config, $table, $ability, $row, $columnKey),
            );

            return self::recordAccessResult($request, $result);
        });
    }

    public static function allowsRelatedModel(
        Request $request,
        TableConfig $config,
        string $ability,
        Model $related,
        ?string $rootModelClass = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($request, $config, $ability, $related, $rootModelClass): bool {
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

            $result = self::memoizedInspect(
                $request,
                $cacheKey,
                static fn (): array => self::inspectRelatedModelAbility($request, $config, $ability, $related, $rootModelClass),
            );

            return self::recordAccessResult($request, $result);
        });
    }

    public static function allowsRelatedModelClass(
        Request $request,
        TableConfig $config,
        string $ability,
        string $relatedClass,
        ?string $rootModelClass = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($request, $config, $ability, $relatedClass, $rootModelClass): bool {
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

            $result = self::memoizedInspect(
                $request,
                $cacheKey,
                static fn (): array => self::inspectRelatedModelClassAbility($request, $config, $ability, $relatedClass, $rootModelClass),
            );

            return self::recordAccessResult($request, $result);
        });
    }

    public static function authorizeExpandableRow(
        ExpandableRow $rowComponent,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
    ): bool {
        return self::withDenialScope($request, static function () use ($rowComponent, $table, $config, $request, $row): bool {
            if (! $rowComponent->isExpandableFor($row, $request)) {
                return false;
            }

            if ($rowComponent->hasExplicitAuthorize() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allows($request, $config, $table, 'view', $row);
        });
    }

    /**
     * Authorize an AttachmentCell action ('view', 'preview', 'download', 'upload', 'delete') with WeakMap memoization.
     */
    public static function authorizeAttachmentAction(
        string $action,
        AttachmentCell $cell,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
        ?AttachmentRecord $record = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($action, $cell, $table, $config, $request, $row, $record): bool {
            $result = self::inspectAttachmentAction($action, $cell, $table, $config, $request, $row, $record);

            return self::recordAccessResult($request, $result);
        });
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectAttachmentAction(
        string $action,
        AttachmentCell $cell,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
        ?AttachmentRecord $record = null,
    ): array {
        if (! in_array($action, ['view', 'preview', 'download', 'upload', 'delete'], true)) {
            return ['allowed' => false, 'message' => null];
        }

        $portal = PartnerPortalContext::fromRequest($request);

        if ($portal !== null && ! self::authorizePortalAttachment($portal, $action, $row, $request)) {
            return ['allowed' => false, 'message' => null];
        }

        $tableAttConfig = $config->getAttachmentConfig();

        if ($tableAttConfig !== null && ! $tableAttConfig->isEnabled()) {
            return ['allowed' => false, 'message' => null];
        }

        if ($action === 'upload' && ! $cell->isUploadConfigured($tableAttConfig)) {
            return ['allowed' => false, 'message' => null];
        }

        if ($action === 'delete' && ! $cell->isDeleteConfigured($tableAttConfig)) {
            return ['allowed' => false, 'message' => null];
        }

        if ($action === 'download' && ! $cell->isDownloadConfigured($tableAttConfig)) {
            return ['allowed' => false, 'message' => null];
        }

        if ($action === 'preview' && ! $cell->isPreviewConfigured()) {
            return ['allowed' => false, 'message' => null];
        }

        $user = $request->user();
        $userId = $user !== null && method_exists($user, 'getAuthIdentifier')
            ? (string) $user->getAuthIdentifier()
            : 'guest';
        $rowKeyPart = match (true) {
            $row instanceof Model => $row::class.':'.(string) ($row->getKey() ?? spl_object_id($row)),
            is_object($row) => $row::class.':'.spl_object_id($row),
            $row !== null => 'val:'.hash('sha256', (string) json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)),
            default => 'null',
        };
        $recordPart = $record !== null ? $record->id : 'null';
        $cacheKey = 'att|'.spl_object_id($table).'|'.spl_object_id($config).'|'.spl_object_id($cell)."|{$userId}|{$action}|{$rowKeyPart}|{$recordPart}";

        return self::memoizedInspect(
            $request,
            $cacheKey,
            static fn (): array => self::inspectAttachmentAuthorization($action, $cell, $table, $config, $request, $row, $record),
        );
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectAttachmentAuthorization(
        string $action,
        AttachmentCell $cell,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
        ?AttachmentRecord $record,
    ): array {
        if ($action === 'preview') {
            $viewCheck = self::inspectAttachmentAction('view', $cell, $table, $config, $request, $row, $record);

            if (! $viewCheck['allowed']) {
                return $viewCheck;
            }

            return [
                'allowed' => $cell->evaluatesAllowPreview($request, $row, $record),
                'message' => null,
            ];
        }

        if ($action === 'download') {
            if ($cell->hasExplicitAuthorization('download')) {
                return [
                    'allowed' => $cell->evaluateExplicitAuthorization('download', $request, $row, $record),
                    'message' => null,
                ];
            }

            $viewCheck = self::inspectAttachmentAction('view', $cell, $table, $config, $request, $row, $record);

            if (! $viewCheck['allowed']) {
                return $viewCheck;
            }

            if ($config->usesPolicy()) {
                return self::inspectAttachmentPolicyAbility($request, $config, $table, ['downloadAttachment', 'view'], $row);
            }

            return ['allowed' => true, 'message' => null];
        }

        if ($cell->hasExplicitAuthorization($action)) {
            return [
                'allowed' => $cell->evaluateExplicitAuthorization($action, $request, $row, $record),
                'message' => null,
            ];
        }

        if ($config->usesPolicy()) {
            $abilities = match ($action) {
                'view' => ['viewAttachments', 'view'],
                'upload' => ['uploadAttachment', 'update'],
                'delete' => ['deleteAttachment', 'update'],
                default => ['view'],
            };

            return self::inspectAttachmentPolicyAbility($request, $config, $table, $abilities, $row);
        }

        return ['allowed' => true, 'message' => null];
    }

    /**
     * @param  list<string>  $abilities
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectAttachmentPolicyAbility(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        array $abilities,
        mixed $row,
    ): array {
        if ($row instanceof Model) {
            $modelClass = $row::class;
        } else {
            [$modelClass, $failed] = self::resolveModelClass($table);

            if ($failed) {
                return ['allowed' => false, 'message' => null];
            }
        }

        $policy = self::resolvePolicyInstance($request, $config, $modelClass);

        if ($policy !== null) {
            if (self::resolvePolicyBeforeMeta($policy::class)['exists']) {
                $before = self::invokePolicyBefore($policy, $request->user(), $abilities[0]);

                if (is_bool($before)) {
                    return ['allowed' => $before, 'message' => null];
                }

                if ($before instanceof AccessResponse) {
                    return self::normalizeAccessResponse($before);
                }
            }

            foreach ($abilities as $ability) {
                if (self::resolvePolicyMethodMeta($policy::class, $ability)['exists'] || Gate::has($ability)) {
                    return $row === null
                        ? self::inspectSchemaLevel($request, $config, $table, $ability)
                        : self::inspectAbility($request, $config, $table, $ability, $row);
                }
            }

            if ($abilities[1] === 'view') {
                return self::inspectTable($table, $config, $request);
            }

            return $row === null
                ? self::inspectSchemaLevel($request, $config, $table, $abilities[1])
                : self::inspectAbility($request, $config, $table, $abilities[1], $row);
        }

        foreach ($abilities as $ability) {
            if (Gate::has($ability)) {
                return $row === null
                    ? self::inspectSchemaLevel($request, $config, $table, $ability)
                    : self::inspectAbility($request, $config, $table, $ability, $row);
            }
        }

        if ($abilities[1] === 'view') {
            return self::inspectTable($table, $config, $request);
        }

        return ['allowed' => false, 'message' => null];
    }

    public static function authorizeQuickCreate(
        QuickCreateConfig $quickCreate,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($quickCreate, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($quickCreate->hasExplicitAuthorize()) {
                return $quickCreate->isAuthorized($request);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'create');
            }

            return $quickCreate->isAuthorized($request);
        });
    }

    public static function authorizeExport(
        ExportConfig $exportConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($exportConfig, $table, $config, $request): bool {
            $portal = PartnerPortalContext::fromRequest($request);

            if ($portal !== null && ! self::authorizePortalExport($portal)) {
                return false;
            }

            if ($exportConfig->hasExplicitAuthorize()) {
                return $exportConfig->isAuthorized($request);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'export');
            }

            return $exportConfig->isAuthorized($request);
        });
    }

    public static function authorizeImport(
        ImportConfig $importConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($importConfig, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($importConfig->hasExplicitAuthorize()) {
                return $importConfig->isAuthorized($request);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'import');
            }

            return $importConfig->isAuthorized($request);
        });
    }

    public static function authorizeViewImportProfiles(
        ImportConfig $importConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($importConfig, $table, $config, $request): bool {
            if (! $importConfig->hasMappingProfiles() || ! self::authorizeImport($importConfig, $table, $config, $request)) {
                return false;
            }

            $profileConfig = $importConfig->getMappingProfileConfig();

            if ($profileConfig !== null && $profileConfig->hasExplicitViewAuthorize()) {
                return $profileConfig->isViewAuthorized($request);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'viewImportProfiles');
            }

            return $profileConfig?->isViewAuthorized($request) ?? true;
        });
    }

    public static function authorizeManageImportProfiles(
        ImportConfig $importConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($importConfig, $table, $config, $request): bool {
            if (! self::authorizeViewImportProfiles($importConfig, $table, $config, $request)) {
                return false;
            }

            $profileConfig = $importConfig->getMappingProfileConfig();

            if ($profileConfig === null || ! $profileConfig->allowsPersonal()) {
                return false;
            }

            $container = Container::getInstance();
            $manager = $container->bound(ImportMappingProfileManager::class)
                ? $container->make(ImportMappingProfileManager::class)
                : new ImportMappingProfileManager;
            $store = $manager->resolveForTable($importConfig);

            if (! $store->isServerBacked()) {
                return false;
            }

            if ($store instanceof DatabaseImportMappingProfileStore && $request->user() === null) {
                return false;
            }

            if ($profileConfig->hasExplicitManageAuthorize()) {
                return $profileConfig->isManageAuthorized($request);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'manageImportProfiles');
            }

            return $profileConfig->isManageAuthorized($request);
        });
    }

    public static function authorizeShareImportProfiles(
        ImportConfig $importConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($importConfig, $table, $config, $request): bool {
            if (! self::authorizeManageImportProfiles($importConfig, $table, $config, $request)) {
                return false;
            }

            $profileConfig = $importConfig->getMappingProfileConfig();

            if ($profileConfig === null || ! $profileConfig->allowsTeamSharing() || $request->user() === null) {
                return false;
            }

            if ($profileConfig->hasExplicitShareAuthorize()) {
                return $profileConfig->isShareAuthorized($request);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'shareImportProfiles');
            }

            return $profileConfig->isShareAuthorized($request);
        });
    }

    public static function authorizeScheduledReports(
        ScheduledReportConfig $scheduleConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($scheduleConfig, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            $exportConfig = $table->export();

            if ($exportConfig === null || ! self::authorizeExport($exportConfig, $table, $config, $request)) {
                return false;
            }

            if ($scheduleConfig->hasExplicitAuthorize()) {
                return $scheduleConfig->isAuthorized($request);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'scheduleExport');
            }

            return $scheduleConfig->isAuthorized($request);
        });
    }

    public static function authorizeAlerts(
        AlertConfig $alertConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($alertConfig, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($alertConfig->hasExplicitAuthorize()) {
                return $alertConfig->isAuthorized($request);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'manageAlerts');
            }

            return $alertConfig->isAuthorized($request);
        });
    }

    public static function authorizeAi(
        AiConfig $aiConfig,
        string $capability,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($aiConfig, $capability, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($capability === 'pin_rows' && ! $config->allowsRowPinning()) {
                return false;
            }

            if (! $aiConfig->isCapabilityEnabled($capability)) {
                return false;
            }

            if ($capability === 'batch_edits' && ! $config->allowsBatchCellEditing()) {
                return false;
            }

            if ($capability === 'saved_views') {
                if (! $config->allowsSavedViews() || $config->getPreferenceDriver() === 'null') {
                    return false;
                }

                if ($config->getPreferenceDriver() === 'database' && $request->user() === null) {
                    return false;
                }
            }

            if ($capability === 'import_assist') {
                $importConfig = $table->import();

                if (! $importConfig instanceof ImportConfig || ! self::authorizeImport($importConfig, $table, $config, $request)) {
                    return false;
                }
            }

            if ($capability === 'compare_rows') {
                $resolver = Container::getInstance()->bound(AiCompareRowsSettingsResolver::class)
                    ? Container::getInstance()->make(AiCompareRowsSettingsResolver::class)
                    : new AiCompareRowsSettingsResolver;

                if ($resolver->resolve($table, $config, $request) === null) {
                    return false;
                }
            }

            if ($capability === 'quick_create') {
                $quickCreate = $table->quickCreate();

                if (! $quickCreate instanceof QuickCreateConfig
                    || $quickCreate->getFields() === []
                    || ! self::authorizeQuickCreate($quickCreate, $table, $config, $request)
                ) {
                    return false;
                }
            }

            if ($capability === 'conditional_formatting') {
                $bridge = new ConditionalFormattingBridge;

                if (! $bridge->isFeaturePresent()
                    || ! $bridge->allowsConditionalFormatting($config)
                    || ! $bridge->canManageConditionalFormatting($config, $request)
                ) {
                    return false;
                }
            }

            if ($capability === 'export_prefill') {
                $exportConfig = $table->export();

                if (! $exportConfig instanceof ExportConfig || ! self::authorizeExport($exportConfig, $table, $config, $request)) {
                    return false;
                }
            }

            if ($capability === 'formula_columns') {
                $bridge = Container::getInstance()->make(AiFormulaBridge::class);
                $bridgeConfig = $bridge->resolveConfig($table, $config, $request);

                if ($bridgeConfig === null || ! $bridgeConfig->authorizedToManage) {
                    return false;
                }
            }

            if ($capability === 'schedule_prefill') {
                if ($request->user() === null) {
                    return false;
                }

                $exportConfig = $table->export();

                if (! $exportConfig instanceof ExportConfig || ! method_exists($exportConfig, 'getScheduledReportConfig')) {
                    return false;
                }

                $scheduleConfig = $exportConfig->getScheduledReportConfig();

                if (! is_object($scheduleConfig) || ! self::isScheduledReportsStoreServerBacked()) {
                    return false;
                }

                if ($scheduleConfig instanceof ScheduledReportConfig) {
                    if (! self::authorizeScheduledReports($scheduleConfig, $table, $config, $request)) {
                        return false;
                    }
                } elseif (! self::authorizeScheduledReportsFallback($exportConfig, $scheduleConfig, $table, $config, $request)) {
                    return false;
                }
            }

            if ($capability === 'alert_prefill') {
                if ($request->user() === null || ! method_exists($table, 'alerts')) {
                    return false;
                }

                $alertConfig = $table->alerts();

                if (! is_object($alertConfig) || ! self::isAlertsStoreServerBacked()) {
                    return false;
                }

                if ($alertConfig instanceof AlertConfig) {
                    if (! self::authorizeAlerts($alertConfig, $table, $config, $request)) {
                        return false;
                    }
                } elseif (! self::authorizeAlertsFallback($alertConfig, $table, $config, $request)) {
                    return false;
                }
            }

            if ($capability === 'approval_triage') {
                if ($request->user() === null) {
                    return false;
                }

                if (! AiApprovalBridge::isAvailableForTable($table, $config, $aiConfig, $request)) {
                    return false;
                }
            }

            $capabilityAuth = $aiConfig->isCapabilityAuthorized($capability, $request);

            if ($capabilityAuth !== null) {
                return $capabilityAuth;
            }

            if ($aiConfig->hasExplicitAuthorize()) {
                return $aiConfig->isAuthorized($request);
            }

            if ($config->usesPolicy()) {
                $ability = match ($capability) {
                    'query' => 'aiQuery',
                    'summarize' => 'aiSummarize',
                    'import_assist' => 'aiImportAssist',
                    'pin_rows' => 'aiPinRows',
                    'compare_rows' => 'aiCompareRows',
                    'actions' => 'aiActions',
                    'bulk_actions' => 'aiBulkActions',
                    'batch_edits' => 'aiBatchEdits',
                    'conditional_formatting' => 'aiConditionalFormatting',
                    'formula_columns' => 'aiFormulaColumns',
                    'saved_views' => 'aiSavedViews',
                    'quick_create' => 'aiQuickCreate',
                    'export_prefill' => 'aiExportPrefill',
                    'schedule_prefill' => 'aiSchedulePrefill',
                    'alert_prefill' => 'aiAlertPrefill',
                    'outlier_investigation' => 'aiOutlierInvestigation',
                    'what_if_simulation' => 'aiWhatIfSimulation',
                    'row_drill_down' => 'aiRowDrillDown',
                    'approval_triage' => 'aiApprovalTriage',
                    'diagnostics' => 'aiDiagnostics',
                    'chart_composer' => 'aiChartComposer',
                    'unit_grounding' => 'aiUnitGrounding',
                    'value_hints' => 'aiValueHints',
                    'clarification_chips' => 'aiClarificationChips',
                    'compound_proposals' => 'aiCompoundProposals',
                    default => null,
                };

                if ($ability === null) {
                    return false;
                }

                return self::allows($request, $config, $table, $ability);
            }

            return $aiConfig->isAuthorized($request);
        });
    }

    public static function isScheduledReportsStoreServerBacked(): bool
    {
        return self::isManagerStoreServerBacked('Tabula\\Exports\\ScheduledExportManager', 'tabula.scheduled_reports.driver');
    }

    public static function isAlertsStoreServerBacked(): bool
    {
        return self::isManagerStoreServerBacked('Tabula\\Alerts\\AlertManager', 'tabula.alerts.driver');
    }

    private static function isManagerStoreServerBacked(string $managerClass, string $driverConfigKey): bool
    {
        if (class_exists($managerClass)) {
            try {
                $container = Container::getInstance();

                if ($container->bound($managerClass)) {
                    $manager = $container->make($managerClass);

                    if (is_object($manager)) {
                        if (method_exists($manager, 'isServerBacked')) {
                            return (bool) $manager->isServerBacked();
                        }

                        if (method_exists($manager, 'driver')) {
                            $store = $manager->driver();

                            if (is_object($store) && method_exists($store, 'isServerBacked')) {
                                return (bool) $store->isServerBacked();
                            }
                        }
                    }
                }
            } catch (Throwable) {
                return false;
            }
        }

        return ContainerConfig::string($driverConfigKey, 'null') !== 'null';
    }

    private static function authorizeScheduledReportsFallback(
        ExportConfig $exportConfig,
        object $scheduleConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if (! self::authorizeExport($exportConfig, $table, $config, $request)) {
            return false;
        }

        if (method_exists($scheduleConfig, 'hasExplicitAuthorize') && $scheduleConfig->hasExplicitAuthorize()) {
            return method_exists($scheduleConfig, 'isAuthorized') && (bool) $scheduleConfig->isAuthorized($request);
        }

        if ($config->usesPolicy()) {
            return self::allows($request, $config, $table, 'scheduleExport');
        }

        return ! method_exists($scheduleConfig, 'isAuthorized') || (bool) $scheduleConfig->isAuthorized($request);
    }

    private static function authorizeAlertsFallback(
        object $alertConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        if (method_exists($alertConfig, 'hasExplicitAuthorize') && $alertConfig->hasExplicitAuthorize()) {
            return method_exists($alertConfig, 'isAuthorized') && (bool) $alertConfig->isAuthorized($request);
        }

        if ($config->usesPolicy()) {
            return self::allows($request, $config, $table, 'manageAlerts');
        }

        return ! method_exists($alertConfig, 'isAuthorized') || (bool) $alertConfig->isAuthorized($request);
    }

    public static function authorizeAiPromptLibrary(
        AiConfig $aiConfig,
        string $ability,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?AiPromptTemplateData $template = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($aiConfig, $ability, $table, $config, $request, $template): bool {
            if (! $aiConfig->allowsPromptLibrary()) {
                return false;
            }

            if (! self::authorizeAi($aiConfig, 'query', $table, $config, $request)
                && ! self::authorizeAi($aiConfig, 'summarize', $table, $config, $request)) {
                return false;
            }

            if (! in_array($ability, ['list', 'create', 'update', 'delete', 'share'], true)) {
                return false;
            }

            if ($ability !== 'list' && ! $aiConfig->allowsSavedPrompts()) {
                return false;
            }

            if ($ability === 'share' && ! $aiConfig->allowsSharedPrompts()) {
                return false;
            }

            if (in_array($ability, ['update', 'delete'], true) && $template !== null) {
                if ($template->source === 'code') {
                    return false;
                }

                $container = Container::getInstance();
                $manager = $container->bound(AiPromptLibraryManager::class)
                    ? $container->make(AiPromptLibraryManager::class)
                    : new AiPromptLibraryManager;

                if (! $manager->isTemplateOwner($template, $request)) {
                    if ($template->scope !== 'team' || ! $aiConfig->canManageSharedPrompts($request)) {
                        return false;
                    }
                }
            }

            $explicitAbility = $aiConfig->isPromptLibraryAbilityAuthorized($ability, $request);

            if ($explicitAbility !== null) {
                return $explicitAbility;
            }

            if ($aiConfig->hasExplicitAuthorize()) {
                return $aiConfig->isAuthorized($request);
            }

            if ($config->usesPolicy()) {
                $policyAbility = match ($ability) {
                    'list' => 'aiPromptLibraryView',
                    'create', 'update', 'delete' => 'aiPromptLibraryManage',
                    'share' => 'aiPromptLibraryShare',
                };

                return self::allows($request, $config, $table, $policyAbility);
            }

            return $aiConfig->isAuthorized($request);
        });
    }

    public static function authorizeViewComments(
        CommentsConfig $commentsConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($commentsConfig, $table, $config, $request, $row): bool {
            $portal = PartnerPortalContext::fromRequest($request);

            if ($portal !== null && ! self::authorizePortalComment($portal, 'view', $row, $request)) {
                return false;
            }

            return self::recordAccessResult(
                $request,
                self::inspectCommentAbility(
                    ability: 'viewComments',
                    override: $commentsConfig->getAuthorizeView(),
                    commentsConfig: $commentsConfig,
                    table: $table,
                    config: $config,
                    request: $request,
                    row: $row,
                    comment: null,
                ),
            );
        });
    }

    public static function authorizeCreateComment(
        CommentsConfig $commentsConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($commentsConfig, $table, $config, $request, $row): bool {
            $portal = PartnerPortalContext::fromRequest($request);

            if ($portal !== null && ! self::authorizePortalComment($portal, 'create', $row, $request)) {
                return false;
            }

            return self::recordAccessResult(
                $request,
                self::inspectCommentAbility(
                    ability: 'createComment',
                    override: $commentsConfig->getAuthorizeCreate(),
                    commentsConfig: $commentsConfig,
                    table: $table,
                    config: $config,
                    request: $request,
                    row: $row,
                    comment: null,
                ),
            );
        });
    }

    public static function authorizeModerateComment(
        CommentsConfig $commentsConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($commentsConfig, $table, $config, $request, $row): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            return self::recordAccessResult(
                $request,
                self::inspectCommentAbility(
                    ability: 'moderateComment',
                    override: $commentsConfig->getAuthorizeModerate(),
                    commentsConfig: $commentsConfig,
                    table: $table,
                    config: $config,
                    request: $request,
                    row: $row,
                    comment: null,
                ),
            );
        });
    }

    public static function authorizeResolveComment(
        CommentsConfig $commentsConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
        ?CommentData $comment = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($commentsConfig, $table, $config, $request, $row, $comment): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $commentsConfig->allowsResolve()) {
                return false;
            }

            if ($comment !== null && $comment->parentId !== null) {
                return false;
            }

            return self::recordAccessResult(
                $request,
                self::inspectCommentAbility(
                    ability: 'resolveComment',
                    override: $commentsConfig->getAuthorizeResolve(),
                    commentsConfig: $commentsConfig,
                    table: $table,
                    config: $config,
                    request: $request,
                    row: $row,
                    comment: $comment,
                ),
            );
        });
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectCommentAbility(
        string $ability,
        Closure|string|bool|null $override,
        CommentsConfig $commentsConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
        ?CommentData $comment,
    ): array {
        if (is_bool($override)) {
            return ['allowed' => $override, 'message' => null];
        }

        $user = $request->user();
        $userId = $user !== null && method_exists($user, 'getAuthIdentifier')
            ? (string) $user->getAuthIdentifier()
            : 'guest';
        $rowCacheId = match (true) {
            $row instanceof Model => $row::class.':'.(string) ($row->getKey() ?? spl_object_id($row)),
            is_object($row) => $row::class.':'.spl_object_id($row),
            $row !== null => 'val:'.hash('sha256', (string) json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)),
            default => '',
        };
        $commentKey = $comment !== null ? $comment->id : '';
        $cacheKey = 'comment|'.spl_object_id($commentsConfig).'|'.spl_object_id($table)."|{$userId}|{$ability}|{$rowCacheId}|{$commentKey}";

        return self::memoizedInspect(
            $request,
            $cacheKey,
            static fn (): array => self::inspectCommentAbilityUncached(
                ability: $ability,
                override: $override,
                commentsConfig: $commentsConfig,
                table: $table,
                config: $config,
                request: $request,
                row: $row,
                comment: $comment,
                userId: $userId,
            ),
        );
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectCommentAbilityUncached(
        string $ability,
        Closure|string|bool|null $override,
        CommentsConfig $commentsConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
        ?CommentData $comment,
        string $userId,
    ): array {
        $user = $request->user();

        if ($override instanceof Closure) {
            return [
                'allowed' => (bool) ($ability === 'resolveComment'
                    ? $override($request, $row, $comment)
                    : $override($request, $row)),
                'message' => null,
            ];
        }

        if (is_string($override) && $override !== '') {
            if ($config->usesPolicy()) {
                return $row === null
                    ? self::inspectSchemaLevel($request, $config, $table, $override)
                    : self::inspectAbility($request, $config, $table, $override, $row);
            }

            [$modelClass] = self::resolveModelClass($table);

            return self::inspectGateAbility($user, $override, $row ?? $modelClass);
        }

        if ($config->usesPolicy()) {
            [$modelClass, $failed] = self::resolveModelClass($table);

            if (! $failed) {
                $policy = self::resolvePolicyInstance($request, $config, $modelClass);

                if ($policy !== null) {
                    if (self::resolvePolicyBeforeMeta($policy::class)['exists']) {
                        $before = self::invokePolicyBefore($policy, $user, $ability);

                        if (is_bool($before)) {
                            return ['allowed' => $before, 'message' => null];
                        }

                        if ($before instanceof AccessResponse) {
                            return self::normalizeAccessResponse($before);
                        }
                    }

                    $meta = self::resolvePolicyMethodMeta($policy::class, $ability);

                    if ($meta['exists']) {
                        if ($user === null && ! $meta['firstAllowsNull']) {
                            return ['allowed' => false, 'message' => null];
                        }

                        if (
                            $row === null
                            && ($meta['requiredParams'] >= 2 || ($meta['secondIsClassParam'] && ! $meta['secondAllowsNull']))
                        ) {
                            return ['allowed' => true, 'message' => null];
                        }

                        $raw = self::invokePolicyMethodRaw(
                            $policy,
                            $ability,
                            $user,
                            $row,
                            $modelClass,
                            $comment,
                        );

                        return $raw instanceof AccessResponse
                            ? self::normalizeAccessResponse($raw)
                            : ['allowed' => (bool) $raw, 'message' => null];
                    }
                }

                if (Gate::has($ability)) {
                    $target = $row ?? $modelClass ?? $config->getPolicyClass();

                    return self::inspectGateAbility($user, $ability, $target);
                }
            }
        }

        $allowed = match ($ability) {
            'viewComments' => true,
            'createComment' => $user !== null,
            'moderateComment' => false,
            'resolveComment' => $user !== null && (
                self::authorizeModerateComment($commentsConfig, $table, $config, $request, $row)
                || ($comment !== null && $comment->authorId === $userId)
                || self::authorizeCreateComment($commentsConfig, $table, $config, $request, $row)
            ),
            default => false,
        };

        return ['allowed' => $allowed, 'message' => null];
    }

    public static function authorizeReorder(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            $auth = $config->getReorderAuthorize();

            if ($auth !== null) {
                return (bool) $auth($request);
            }

            if ($config->usesPolicy()) {
                return self::allowsSchemaLevel($request, $config, $table, 'update');
            }

            return true;
        });
    }

    public static function authorizeShareableSnapshot(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $config->allowsShareableSnapshots()) {
                return false;
            }

            $auth = $config->getShareableSnapshotAuthorize();

            if ($auth !== null) {
                return (bool) $auth($request);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'createSnapshot');
            }

            return true;
        });
    }

    public static function authorizeChangeHistoryView(
        ChangeHistoryConfig $history,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($history, $table, $config, $request, $row): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($history->hasExplicitViewAuthorize()) {
                return $history->isViewAuthorized($request, $row);
            }

            if ($config->usesPolicy()) {
                return self::authorizeChangeHistoryAbility(
                    request: $request,
                    config: $config,
                    table: $table,
                    primaryAbility: 'viewChangeHistory',
                    fallbackAbility: $row === null ? 'viewAny' : 'view',
                    row: $row,
                    schemaFallbackUsesSchemaLevel: false,
                );
            }

            return true;
        });
    }

    public static function authorizeChangeHistoryRevert(
        ChangeHistoryConfig $history,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row = null,
        ?string $columnKey = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($history, $table, $config, $request, $row, $columnKey): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $history->allowsFieldRevert() && ! $history->allowsVersionRestore()) {
                return false;
            }

            if ($history->hasExplicitRevertAuthorize()) {
                return $history->isRevertAuthorized($request, $row, $columnKey);
            }

            if ($config->usesPolicy()) {
                return self::authorizeChangeHistoryAbility(
                    request: $request,
                    config: $config,
                    table: $table,
                    primaryAbility: 'revertChangeHistory',
                    fallbackAbility: 'update',
                    row: $row,
                    schemaFallbackUsesSchemaLevel: true,
                );
            }

            return $request->user() !== null || $config->allowsGuestMutations();
        });
    }

    private static function authorizeChangeHistoryAbility(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $primaryAbility,
        string $fallbackAbility,
        mixed $row,
        bool $schemaFallbackUsesSchemaLevel,
    ): bool {
        [$modelClass, $failed] = $row instanceof Model
            ? [$row::class, false]
            : self::resolveModelClass($table);

        if ($failed) {
            return false;
        }

        $policy = self::resolvePolicyInstance($request, $config, $modelClass);

        if ($policy !== null) {
            if (self::resolvePolicyBeforeMeta($policy::class)['exists']) {
                $before = self::invokePolicyBefore($policy, $request->user(), $primaryAbility);

                if (is_bool($before)) {
                    return $before;
                }

                if ($before instanceof AccessResponse) {
                    return self::recordAccessResult($request, self::normalizeAccessResponse($before));
                }
            }

            if (self::resolvePolicyMethodMeta($policy::class, $primaryAbility)['exists']) {
                return $row === null
                    ? self::allowsSchemaLevel($request, $config, $table, $primaryAbility)
                    : self::allows($request, $config, $table, $primaryAbility, $row);
            }
        }

        if (Gate::has($primaryAbility)) {
            return self::allows($request, $config, $table, $primaryAbility, $row);
        }

        if ($row === null && $schemaFallbackUsesSchemaLevel) {
            return self::allowsSchemaLevel($request, $config, $table, $fallbackAbility);
        }

        return self::allows($request, $config, $table, $fallbackAbility, $row);
    }

    public static function authorizeCreateFrozenSnapshot(
        FrozenSnapshotConfig $frozenConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($frozenConfig, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($frozenConfig->hasExplicitAuthorizeCreate()) {
                return $frozenConfig->isCreateAuthorized($request);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'createFrozenSnapshot');
            }

            return $frozenConfig->isCreateAuthorized($request);
        });
    }

    public static function authorizeViewFrozenSnapshot(
        FrozenSnapshotConfig $frozenConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?FrozenSnapshotRecord $snapshot = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($frozenConfig, $table, $config, $request, $snapshot): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($frozenConfig->hasExplicitAuthorizeView()) {
                return $frozenConfig->isViewAuthorized($request, $snapshot);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'viewFrozenSnapshot', $snapshot);
            }

            return $frozenConfig->isViewAuthorized($request, $snapshot);
        });
    }

    public static function authorizeSignOffFrozenSnapshot(
        FrozenSnapshotConfig $frozenConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?FrozenSnapshotRecord $snapshot = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($frozenConfig, $table, $config, $request, $snapshot): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($frozenConfig->hasExplicitAuthorizeSignOff()) {
                return $frozenConfig->isSignOffAuthorized($request, $snapshot);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'signOffFrozenSnapshot', $snapshot);
            }

            return $frozenConfig->isSignOffAuthorized($request, $snapshot);
        });
    }

    public static function authorizeDeleteFrozenSnapshot(
        FrozenSnapshotConfig $frozenConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?FrozenSnapshotRecord $snapshot = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($frozenConfig, $table, $config, $request, $snapshot): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($frozenConfig->hasExplicitAuthorizeDelete()) {
                return $frozenConfig->isDeleteAuthorized($request, $snapshot);
            }

            if ($config->usesPolicy()) {
                return self::allows($request, $config, $table, 'deleteFrozenSnapshot', $snapshot);
            }

            return $frozenConfig->isDeleteAuthorized($request, $snapshot);
        });
    }

    public static function authorizeKanbanMoveForSchema(
        KanbanView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isMoveAuthorized($request)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeMove() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allowsSchemaLevel($request, $config, $table, 'update');
        });
    }

    public static function authorizeKanbanMove(
        KanbanView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request, $row): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isMoveAuthorized($request, $row)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeMove() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allows($request, $config, $table, 'update', $row);
        });
    }

    public static function authorizeCalendarRescheduleForSchema(
        CalendarView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isRescheduleAuthorized($request)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeReschedule() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allowsSchemaLevel($request, $config, $table, 'update');
        });
    }

    public static function authorizeCalendarReschedule(
        CalendarView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request, $row): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isRescheduleAuthorized($request, $row)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeReschedule() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allows($request, $config, $table, 'update', $row);
        });
    }

    public static function authorizeTreeReparentForSchema(
        TreeGridView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isReparentable() || ! $view->isAuthorized($request)) {
                return false;
            }

            if (! $view->isReparentAuthorized($request)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeReparent() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allowsSchemaLevel($request, $config, $table, 'update');
        });
    }

    public static function authorizeTreeReparentForRow(
        TreeGridView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $source,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request, $source): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isReparentable()) {
                return false;
            }

            if (! $view->isReparentAuthorizedForRow($request, $source)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeReparent() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allows($request, $config, $table, 'update', $source);
        });
    }

    public static function authorizeTreeReparent(
        TreeGridView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $source,
        mixed $targetParent = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request, $source, $targetParent): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isReparentable()) {
                return false;
            }

            if (! $view->isReparentAuthorized($request, $source, $targetParent)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeReparent() || ! $config->usesPolicy()) {
                return true;
            }

            if (! self::allows($request, $config, $table, 'update', $source)) {
                return false;
            }

            if ($targetParent !== null) {
                $targetAbility = $view->requiresTargetUpdatePolicy() ? 'update' : 'view';

                if (! self::allows($request, $config, $table, $targetAbility, $targetParent)) {
                    return false;
                }
            }

            return true;
        });
    }

    public static function authorizeGanttRescheduleForSchema(
        GanttView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isRescheduleAuthorized($request)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeReschedule() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allowsSchemaLevel($request, $config, $table, 'update');
        });
    }

    public static function authorizeGanttReschedule(
        GanttView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request, $row): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isRescheduleAuthorized($request, $row)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeReschedule() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allows($request, $config, $table, 'update', $row);
        });
    }

    public static function authorizeGanttResizeForSchema(
        GanttView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isResizeAuthorized($request)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeResize() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allowsSchemaLevel($request, $config, $table, 'update');
        });
    }

    public static function authorizeGanttResize(
        GanttView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request, $row): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isResizeAuthorized($request, $row)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeResize() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allows($request, $config, $table, 'update', $row);
        });
    }

    public static function authorizeGanttReassignForSchema(
        GanttView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isReassignAuthorized($request)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeReassign() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allowsSchemaLevel($request, $config, $table, 'update');
        });
    }

    public static function authorizeGanttReassign(
        GanttView $view,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        mixed $row,
    ): bool {
        return self::withDenialScope($request, static function () use ($view, $table, $config, $request, $row): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $view->isReassignAuthorized($request, $row)) {
                return false;
            }

            if ($view->hasExplicitAuthorizeReassign() || ! $config->usesPolicy()) {
                return true;
            }

            return self::allows($request, $config, $table, 'update', $row);
        });
    }

    /**
     * Authorize partner portal grant management (list/create/revoke) on host routes only.
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function authorizePartnerPortalManage(
        PartnerPortalConfig $portalConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($portalConfig, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! $portalConfig->canManage($request)) {
                return false;
            }

            if (! $config->usesPolicy()) {
                return true;
            }

            $userId = self::resolveMemoUserId($request);
            $cacheKey = 'portal_manage|'.spl_object_id($portalConfig).'|'.spl_object_id($table)."|{$userId}";

            $result = self::memoizedInspect(
                $request,
                $cacheKey,
                static fn (): array => self::inspectOptionalPolicyAbility(
                    request: $request,
                    config: $config,
                    table: $table,
                    primaryAbility: 'managePartnerPortals',
                    fallback: static fn (): array => self::inspectSchemaLevel($request, $config, $table, 'update'),
                ),
            );

            return self::recordAccessResult($request, $result);
        });
    }

    public static function authorizePortalColumn(PartnerPortalContext $portal, string $columnKey): bool
    {
        return $portal->config !== null && $portal->allowsColumn($columnKey);
    }

    public static function authorizePortalColumnEdit(
        PartnerPortalContext $portal,
        string $columnKey,
        mixed $row,
        Request $request,
    ): bool {
        if ($portal->config === null || ! $portal->allowsEditableColumn($columnKey)) {
            return false;
        }

        if ($row !== null) {
            if (! (new PartnerPortalScopeEnforcer)->rowMatchesScope($row, $portal->grant, $portal->config)) {
                return false;
            }

            if (! $portal->config->canEditRow($row, $portal->grant, $request)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Action<mixed>  $action
     */
    public static function authorizePortalAction(
        PartnerPortalContext $portal,
        Action $action,
        mixed $row,
        Request $request,
    ): bool {
        if ($portal->config === null) {
            return false;
        }

        if ($action instanceof MergeRecordsAction || $action instanceof ArtisanAction) {
            return false;
        }

        if ($action instanceof BulkAction && ! $portal->allowsBulkActions()) {
            return false;
        }

        if (! $portal->allowsAction($action->getKey())) {
            return false;
        }

        if ($row !== null) {
            if (! (new PartnerPortalScopeEnforcer)->rowMatchesScope($row, $portal->grant, $portal->config)) {
                return false;
            }

            if (! $portal->config->canRunActionOnRow($row, $portal->grant, $request)) {
                return false;
            }
        }

        return true;
    }

    public static function authorizePortalAttachment(
        PartnerPortalContext $portal,
        string $action,
        mixed $row,
        Request $request,
    ): bool {
        if ($portal->config === null) {
            return false;
        }

        $allowed = match ($action) {
            'view', 'preview', 'download' => $portal->allowsAttachmentsView(),
            'upload' => $portal->allowsAttachmentsUpload(),
            'delete' => $portal->allowsAttachmentsDelete(),
            default => false,
        };

        if (! $allowed) {
            return false;
        }

        if ($row !== null) {
            if (! (new PartnerPortalScopeEnforcer)->rowMatchesScope($row, $portal->grant, $portal->config)) {
                return false;
            }

            if (! $portal->config->canAccessAttachment($row, $portal->grant, $request)) {
                return false;
            }
        }

        return true;
    }

    public static function authorizePortalComment(
        PartnerPortalContext $portal,
        string $action,
        mixed $row,
        Request $request,
    ): bool {
        if ($portal->config === null) {
            return false;
        }

        $allowed = match ($action) {
            'view' => $portal->allowsCommentsView(),
            'create' => $portal->allowsCommentsCreate(),
            default => false,
        };

        if (! $allowed) {
            return false;
        }

        if ($row !== null) {
            if (! (new PartnerPortalScopeEnforcer)->rowMatchesScope($row, $portal->grant, $portal->config)) {
                return false;
            }

            if (! $portal->config->canAccessComment($row, $portal->grant, $request)) {
                return false;
            }
        }

        return true;
    }

    public static function authorizePortalExport(PartnerPortalContext $portal, ?string $format = null): bool
    {
        return $portal->config !== null && $portal->allowsExports($format);
    }

    /**
     * Authorize row-trigger dry-run / management operations (never allowed inside partner portals).
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function authorizeRowTriggers(
        RowTriggerConfig $triggerConfig,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($triggerConfig, $table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($triggerConfig->hasExplicitAuthorize()) {
                return $triggerConfig->isAuthorized($request);
            }

            if (! $config->usesPolicy()) {
                return $triggerConfig->isAuthorized($request);
            }

            $userId = self::resolveMemoUserId($request);
            $cacheKey = 'row_triggers|'.spl_object_id($triggerConfig).'|'.spl_object_id($table)."|{$userId}";

            $result = self::memoizedInspect(
                $request,
                $cacheKey,
                static fn (): array => self::inspectOptionalPolicyAbility(
                    request: $request,
                    config: $config,
                    table: $table,
                    primaryAbility: 'manageRowTriggers',
                    fallback: static fn (): array => self::inspectSchemaLevel($request, $config, $table, 'update'),
                ),
            );

            return self::recordAccessResult($request, $result);
        });
    }

    /**
     * Authorize viewing data-hygiene issues and/or duplicate candidate clusters (never allowed in portals).
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function authorizeHygiene(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        ?string $scope = null,
    ): bool {
        return self::withDenialScope($request, static function () use ($table, $config, $request, $scope): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if ($scope !== null && ! in_array($scope, ['issues', 'duplicates'], true)) {
                return false;
            }

            $hygiene = $table->dataHygiene();
            $duplicates = $table->duplicateDetection();

            if ($scope === 'issues' && $hygiene === null) {
                return false;
            }

            if ($scope === 'duplicates' && $duplicates === null) {
                return false;
            }

            if ($hygiene === null && $duplicates === null) {
                return false;
            }

            $userId = self::resolveMemoUserId($request);
            $cacheKey = 'hygiene|'.spl_object_id($table).'|'.spl_object_id($config)."|{$userId}|view|".($scope ?? 'any');

            $result = self::memoizedInspect(
                $request,
                $cacheKey,
                static function () use ($hygiene, $duplicates, $table, $config, $request, $scope): array {
                    $issuesAllowed = false;
                    $issuesMessage = null;

                    if ($hygiene !== null && $scope !== 'duplicates') {
                        $issuesCheck = self::inspectHygieneConfigView($hygiene, $table, $config, $request);
                        $issuesAllowed = $issuesCheck['allowed'];
                        $issuesMessage = $issuesCheck['message'];
                    }

                    $duplicatesAllowed = false;
                    $duplicatesMessage = null;

                    if ($duplicates !== null && $scope !== 'issues') {
                        $dupCheck = self::inspectDuplicateConfigView($duplicates, $table, $config, $request);
                        $duplicatesAllowed = $dupCheck['allowed'];
                        $duplicatesMessage = $dupCheck['message'];
                    }

                    if ($scope === 'issues') {
                        return ['allowed' => $issuesAllowed, 'message' => $issuesMessage];
                    }

                    if ($scope === 'duplicates') {
                        return ['allowed' => $duplicatesAllowed, 'message' => $duplicatesMessage];
                    }

                    return $issuesAllowed || $duplicatesAllowed
                        ? ['allowed' => true, 'message' => null]
                        : ['allowed' => false, 'message' => $issuesMessage ?? $duplicatesMessage];
                },
            );

            return self::recordAccessResult($request, $result);
        });
    }

    /**
     * Authorize triggering a manual data-hygiene or duplicate scan (never allowed in portals).
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function authorizeHygieneScan(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
        string $scope = 'all',
    ): bool {
        return self::withDenialScope($request, static function () use ($table, $config, $request, $scope): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            if (! in_array($scope, ['all', 'issues', 'duplicates'], true)) {
                return false;
            }

            $hygiene = $table->dataHygiene();
            $duplicates = $table->duplicateDetection();

            if ($scope === 'issues' && $hygiene === null) {
                return false;
            }

            if ($scope === 'duplicates' && $duplicates === null) {
                return false;
            }

            if ($hygiene === null && $duplicates === null) {
                return false;
            }

            $userId = self::resolveMemoUserId($request);
            $cacheKey = 'hygiene|'.spl_object_id($table).'|'.spl_object_id($config)."|{$userId}|scan|{$scope}";

            $result = self::memoizedInspect(
                $request,
                $cacheKey,
                static function () use ($hygiene, $duplicates, $table, $config, $request, $scope): array {
                    $issuesCheck = null;
                    $dupCheck = null;

                    if ($hygiene !== null && $scope !== 'duplicates') {
                        $issuesCheck = self::inspectHygieneConfigScan($hygiene, $table, $config, $request);
                    }

                    if ($duplicates !== null && $scope !== 'issues') {
                        $dupCheck = self::inspectDuplicateConfigScan($duplicates, $table, $config, $request);
                    }

                    if ($scope === 'issues') {
                        return $issuesCheck ?? ['allowed' => false, 'message' => null];
                    }

                    if ($scope === 'duplicates') {
                        return $dupCheck ?? ['allowed' => false, 'message' => null];
                    }

                    if ($issuesCheck !== null && ! $issuesCheck['allowed']) {
                        return $issuesCheck;
                    }

                    if ($dupCheck !== null && ! $dupCheck['allowed']) {
                        return $dupCheck;
                    }

                    return ['allowed' => true, 'message' => null];
                },
            );

            return self::recordAccessResult($request, $result);
        });
    }

    /**
     * Authorize dismissing or restoring a duplicate candidate cluster (never allowed in portals).
     *
     * @param  AbstractTable<mixed>  $table
     */
    public static function authorizeDuplicateDismiss(
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): bool {
        return self::withDenialScope($request, static function () use ($table, $config, $request): bool {
            if (PartnerPortalContext::isPortalRequest($request)) {
                return false;
            }

            $duplicates = $table->duplicateDetection();

            if ($duplicates === null) {
                return false;
            }

            $userId = self::resolveMemoUserId($request);
            $cacheKey = 'hygiene|'.spl_object_id($table).'|'.spl_object_id($config)."|{$userId}|dismiss";

            $result = self::memoizedInspect(
                $request,
                $cacheKey,
                static function () use ($duplicates, $table, $config, $request): array {
                    if ($duplicates->hasExplicitAuthorizeDismiss() || $duplicates->hasExplicitAuthorize()) {
                        return ['allowed' => $duplicates->isDismissAuthorized($request), 'message' => null];
                    }

                    if (! $config->usesPolicy()) {
                        return ['allowed' => $duplicates->isDismissAuthorized($request), 'message' => null];
                    }

                    return self::inspectOptionalPolicyAbility(
                        request: $request,
                        config: $config,
                        table: $table,
                        primaryAbility: 'dismissDuplicateCluster',
                        fallback: static fn (): array => self::inspectSchemaLevel($request, $config, $table, 'update'),
                    );
                },
            );

            return self::recordAccessResult($request, $result);
        });
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectHygieneConfigView(
        DataHygieneConfig $hygiene,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): array {
        if ($hygiene->hasExplicitAuthorize()) {
            return ['allowed' => $hygiene->isAuthorized($request), 'message' => null];
        }

        if (! $config->usesPolicy()) {
            return ['allowed' => $hygiene->isAuthorized($request), 'message' => null];
        }

        return self::inspectOptionalPolicyAbility(
            request: $request,
            config: $config,
            table: $table,
            primaryAbility: 'viewHygiene',
            fallback: static fn (): array => self::inspectAbility($request, $config, $table, 'viewAny'),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectDuplicateConfigView(
        DuplicateDetectionConfig $duplicates,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): array {
        if ($duplicates->hasExplicitAuthorize()) {
            return ['allowed' => $duplicates->isAuthorized($request), 'message' => null];
        }

        if (! $config->usesPolicy()) {
            return ['allowed' => $duplicates->isAuthorized($request), 'message' => null];
        }

        return self::inspectOptionalPolicyAbility(
            request: $request,
            config: $config,
            table: $table,
            primaryAbility: 'viewHygiene',
            fallback: static fn (): array => self::inspectAbility($request, $config, $table, 'viewAny'),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectHygieneConfigScan(
        DataHygieneConfig $hygiene,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): array {
        if ($hygiene->hasExplicitAuthorizeScan() || $hygiene->hasExplicitAuthorize()) {
            return ['allowed' => $hygiene->isScanAuthorized($request), 'message' => null];
        }

        if (! $config->usesPolicy()) {
            return ['allowed' => $hygiene->isScanAuthorized($request), 'message' => null];
        }

        return self::inspectOptionalPolicyAbility(
            request: $request,
            config: $config,
            table: $table,
            primaryAbility: 'scanHygiene',
            fallback: static fn (): array => self::inspectSchemaLevel($request, $config, $table, 'update'),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectDuplicateConfigScan(
        DuplicateDetectionConfig $duplicates,
        AbstractTable $table,
        TableConfig $config,
        Request $request,
    ): array {
        if ($duplicates->hasExplicitAuthorize()) {
            return ['allowed' => $duplicates->isAuthorized($request), 'message' => null];
        }

        if (! $config->usesPolicy()) {
            return ['allowed' => $duplicates->isAuthorized($request), 'message' => null];
        }

        return self::inspectOptionalPolicyAbility(
            request: $request,
            config: $config,
            table: $table,
            primaryAbility: 'scanHygiene',
            fallback: static fn (): array => self::inspectSchemaLevel($request, $config, $table, 'update'),
        );
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @param  Closure(): array{allowed: bool, message: ?string}  $fallback
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectOptionalPolicyAbility(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $primaryAbility,
        Closure $fallback,
    ): array {
        [$modelClass, $failed] = self::resolveModelClass($table);

        if ($failed) {
            return ['allowed' => false, 'message' => null];
        }

        $policy = self::resolvePolicyInstance($request, $config, $modelClass);

        if ($policy !== null) {
            if (self::resolvePolicyBeforeMeta($policy::class)['exists']) {
                $before = self::invokePolicyBefore($policy, $request->user(), $primaryAbility);

                if (is_bool($before)) {
                    return ['allowed' => $before, 'message' => null];
                }

                if ($before instanceof AccessResponse) {
                    return self::normalizeAccessResponse($before);
                }
            }

            if (self::resolvePolicyMethodMeta($policy::class, $primaryAbility)['exists']) {
                return self::inspectSchemaLevel($request, $config, $table, $primaryAbility);
            }
        }

        if (Gate::has($primaryAbility)) {
            return self::inspectAbility($request, $config, $table, $primaryAbility);
        }

        return $fallback();
    }

    private static function resolveMemoUserId(Request $request): string
    {
        $user = $request->user();

        return $user !== null && method_exists($user, 'getAuthIdentifier')
            ? (string) $user->getAuthIdentifier()
            : 'guest';
    }

    public static function allows(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $ability,
        mixed $model = null,
    ): bool {
        return self::inspectAbilityForRequest($request, $config, $table, $ability, $model)['allowed'];
    }

    public static function allowsSchemaLevel(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $ability,
    ): bool {
        return self::withDenialScope($request, static fn (): bool => self::recordAccessResult(
            $request,
            self::inspectSchemaLevel($request, $config, $table, $ability),
        ));
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectSchemaLevel(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $ability,
    ): array {
        [$modelClass, $failed] = self::resolveModelClass($table);

        if ($failed) {
            return ['allowed' => false, 'message' => null];
        }

        $policy = self::resolvePolicyInstance($request, $config, $modelClass);

        if ($modelClass === null && $policy === null) {
            return ['allowed' => false, 'message' => null];
        }

        if ($policy !== null) {
            $meta = self::resolvePolicyMethodMeta($policy::class, $ability);

            if ($meta['exists'] && ($meta['requiredParams'] >= 2 || ($meta['secondIsClassParam'] && ! $meta['secondAllowsNull']))) {
                if (self::resolvePolicyBeforeMeta($policy::class)['exists']) {
                    $before = self::invokePolicyBefore($policy, $request->user(), $ability);

                    if (is_bool($before)) {
                        return ['allowed' => $before, 'message' => null];
                    }

                    if ($before instanceof AccessResponse) {
                        return self::normalizeAccessResponse($before);
                    }
                }

                if ($request->user() === null && ! $meta['firstAllowsNull']) {
                    return ['allowed' => false, 'message' => null];
                }

                return ['allowed' => true, 'message' => null];
            }
        }

        return self::inspectAbility($request, $config, $table, $ability);
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectAbility(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $ability,
        mixed $model = null,
    ): array {
        if (! $config->usesPolicy()) {
            return ['allowed' => true, 'message' => null];
        }

        if ($model instanceof Model) {
            $modelClass = $model::class;
        } else {
            [$modelClass, $failed] = self::resolveModelClass($table);

            if ($failed) {
                return ['allowed' => false, 'message' => null];
            }
        }

        $explicitPolicyClass = $config->getPolicyClass();
        $hasExplicitPolicy = is_string($explicitPolicyClass) && $explicitPolicyClass !== '';

        if ($modelClass === null && ! $hasExplicitPolicy) {
            return ['allowed' => false, 'message' => null];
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

        return self::memoizedInspect($request, $cacheKey, static function () use ($request, $config, $modelClass, $ability, $model, $user): array {
            $policy = self::resolvePolicyInstance($request, $config, $modelClass);
            $target = $model ?? $modelClass;

            return $policy !== null
                ? self::inspectPolicyObject($request, $policy, $model, $modelClass, $ability)
                : self::inspectGateAbility($user, $ability, $target);
        });
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectRelatedModelAbility(
        Request $request,
        TableConfig $config,
        string $ability,
        Model $related,
        ?string $rootModelClass = null,
    ): array {
        if ($rootModelClass !== null && $rootModelClass !== '' && $related::class === $rootModelClass) {
            $policy = self::resolvePolicyInstance($request, $config, $related::class);

            if ($policy !== null) {
                return self::inspectPolicyObject($request, $policy, $related, $related::class, $ability);
            }

            return self::inspectGateAbility($request->user(), $ability, $related);
        }

        $relatedPolicy = self::resolveGatePolicy($request, $related::class);

        if ($relatedPolicy !== null) {
            return self::inspectPolicyObject($request, $relatedPolicy, $related, $related::class, $ability);
        }

        $explicitClass = $config->getPolicyClass();

        if (is_string($explicitClass) && $explicitClass !== '') {
            $explicitPolicy = self::resolveExplicitPolicy($request, $explicitClass);

            if ($explicitPolicy !== null && self::policyMethodAcceptsModel($explicitPolicy, $ability, $related)) {
                return self::inspectPolicyObject($request, $explicitPolicy, $related, $related::class, $ability);
            }
        }

        return self::inspectGateAbility($request->user(), $ability, $related);
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectRelatedModelClassAbility(
        Request $request,
        TableConfig $config,
        string $ability,
        string $relatedClass,
        ?string $rootModelClass = null,
    ): array {
        if ($rootModelClass !== null && $rootModelClass !== '' && $relatedClass === $rootModelClass) {
            $policy = self::resolvePolicyInstance($request, $config, $relatedClass);

            if ($policy !== null) {
                return self::inspectPolicyObject($request, $policy, null, $relatedClass, $ability);
            }

            return self::inspectGateAbility($request->user(), $ability, $relatedClass);
        }

        $relatedPolicy = self::resolveGatePolicy($request, $relatedClass);

        if ($relatedPolicy !== null) {
            return self::inspectPolicyObject($request, $relatedPolicy, null, $relatedClass, $ability);
        }

        return self::inspectGateAbility($request->user(), $ability, $relatedClass);
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectPolicyObject(
        Request $request,
        object $policy,
        mixed $model,
        ?string $modelClass,
        string $ability,
    ): array {
        $user = $request->user();
        $target = $model ?? $modelClass;
        $methodExists = self::resolvePolicyMethodMeta($policy::class, $ability)['exists'];

        if (! $methodExists && Gate::has($ability)) {
            return self::inspectGateAbility($user, $ability, $target);
        }

        if (self::resolvePolicyBeforeMeta($policy::class)['exists']) {
            $before = self::invokePolicyBefore($policy, $user, $ability);

            if (is_bool($before)) {
                return ['allowed' => $before, 'message' => null];
            }

            if ($before instanceof AccessResponse) {
                return self::normalizeAccessResponse($before);
            }
        }

        if (! $methodExists) {
            if (in_array($ability, [
                'export',
                'import',
                'viewImportProfiles',
                'manageImportProfiles',
                'scheduleExport',
                'manageAlerts',
                'createSnapshot',
                'createFrozenSnapshot',
                'viewFrozenSnapshot',
                'signOffFrozenSnapshot',
                'deleteFrozenSnapshot',
                'aiQuery',
                'aiSummarize',
                'aiImportAssist',
                'aiPinRows',
                'aiCompareRows',
                'aiActions',
                'aiBulkActions',
                'aiBatchEdits',
                'aiConditionalFormatting',
                'aiFormulaColumns',
                'aiSavedViews',
                'aiQuickCreate',
                'aiExportPrefill',
                'aiSchedulePrefill',
                'aiAlertPrefill',
                'aiOutlierInvestigation',
                'aiWhatIfSimulation',
                'aiRowDrillDown',
                'aiApprovalTriage',
                'aiDiagnostics',
                'aiChartComposer',
                'aiUnitGrounding',
                'aiValueHints',
                'aiClarificationChips',
                'aiPromptLibraryView',
                'aiPromptLibraryManage',
                'aiPromptLibraryShare',
            ], true)) {
                return ['allowed' => true, 'message' => null];
            }

            return ['allowed' => false, 'message' => null];
        }

        $raw = self::invokePolicyMethodRaw($policy, $ability, $user, $model, $modelClass);

        if ($raw instanceof AccessResponse) {
            return self::normalizeAccessResponse($raw);
        }

        return ['allowed' => (bool) $raw, 'message' => null];
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectGateAbility(mixed $user, string $ability, mixed $target): array
    {
        return self::normalizeAccessResponse(Gate::forUser($user)->inspect($ability, $target));
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function normalizeAccessResponse(AccessResponse $response): array
    {
        if ($response->allowed()) {
            return ['allowed' => true, 'message' => null];
        }

        $message = $response->message();

        return [
            'allowed' => false,
            'message' => is_string($message) && trim($message) !== '' ? trim($message) : null,
        ];
    }

    private static function policyMethodAcceptsModel(object $policy, string $ability, Model $model): bool
    {
        $meta = self::resolvePolicyMethodMeta($policy::class, $ability);

        if (! $meta['exists']) {
            return false;
        }

        foreach ($meta['acceptedModelClasses'] as $acceptedClass) {
            if (is_a($model, $acceptedClass)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  class-string  $policyClass
     * @return array{
     *     exists: bool,
     *     paramCount: int,
     *     requiredParams: int,
     *     firstAllowsNull: bool,
     *     secondAllowsNull: bool,
     *     secondIsClassParam: bool,
     *     secondIsBuiltinString: bool,
     *     acceptedModelClasses: list<class-string<Model>>,
     * }
     */
    private static function resolvePolicyMethodMeta(string $policyClass, string $ability): array
    {
        $cacheKey = $policyClass.'::'.$ability;

        if (isset(self::$policyMethodMeta[$cacheKey])) {
            return self::$policyMethodMeta[$cacheKey];
        }

        if (! method_exists($policyClass, $ability)) {
            return self::$policyMethodMeta[$cacheKey] = [
                'exists' => false,
                'paramCount' => 0,
                'requiredParams' => 0,
                'firstAllowsNull' => true,
                'secondAllowsNull' => false,
                'secondIsClassParam' => false,
                'secondIsBuiltinString' => false,
                'acceptedModelClasses' => [],
            ];
        }

        $ref = new ReflectionMethod($policyClass, $ability);
        $params = $ref->getParameters();
        $paramCount = count($params);
        $secondType = $paramCount >= 2 ? $params[1]->getType() : null;

        return self::$policyMethodMeta[$cacheKey] = [
            'exists' => true,
            'paramCount' => $paramCount,
            'requiredParams' => $ref->getNumberOfRequiredParameters(),
            'firstAllowsNull' => $paramCount >= 1 ? $params[0]->allowsNull() : true,
            'secondAllowsNull' => $paramCount >= 2 ? $params[1]->allowsNull() : false,
            'secondIsClassParam' => $secondType instanceof ReflectionNamedType && ! $secondType->isBuiltin(),
            'secondIsBuiltinString' => $secondType instanceof ReflectionNamedType && $secondType->isBuiltin() && $secondType->getName() === 'string',
            'acceptedModelClasses' => $secondType !== null ? self::extractAcceptedModelClasses($secondType) : [],
        ];
    }

    /**
     * @param  class-string  $policyClass
     * @return array{exists: bool, firstAllowsNull: bool}
     */
    private static function resolvePolicyBeforeMeta(string $policyClass): array
    {
        if (isset(self::$policyBeforeMeta[$policyClass])) {
            return self::$policyBeforeMeta[$policyClass];
        }

        if (! method_exists($policyClass, 'before')) {
            return self::$policyBeforeMeta[$policyClass] = [
                'exists' => false,
                'firstAllowsNull' => false,
            ];
        }

        $ref = new ReflectionMethod($policyClass, 'before');
        $params = $ref->getParameters();

        return self::$policyBeforeMeta[$policyClass] = [
            'exists' => true,
            'firstAllowsNull' => $params === [] || $params[0]->allowsNull(),
        ];
    }

    /**
     * @return list<class-string<Model>>
     */
    private static function extractAcceptedModelClasses(?ReflectionType $type): array
    {
        if ($type === null) {
            return [];
        }

        if ($type instanceof ReflectionNamedType) {
            if ($type->isBuiltin()) {
                return [];
            }

            $typeName = $type->getName();

            if ($typeName === Model::class || ! class_exists($typeName) || ! is_subclass_of($typeName, Model::class)) {
                return [];
            }

            if ((new ReflectionClass($typeName))->isAbstract()) {
                return [];
            }

            return [$typeName];
        }

        if ($type instanceof ReflectionUnionType) {
            $classes = [];

            foreach ($type->getTypes() as $member) {
                foreach (self::extractAcceptedModelClasses($member) as $className) {
                    $classes[] = $className;
                }
            }

            return $classes;
        }

        return [];
    }

    private static function resolvePolicyInstance(Request $request, TableConfig $config, ?string $modelClass): ?object
    {
        $explicitClass = $config->getPolicyClass();

        if ($explicitClass !== null && $explicitClass !== '') {
            return self::resolveExplicitPolicy($request, $explicitClass);
        }

        if ($modelClass === null) {
            return null;
        }

        return self::resolveGatePolicy($request, $modelClass);
    }

    private static function resolveExplicitPolicy(Request $request, string $policyClass): ?object
    {
        self::$policyInstanceCache ??= new WeakMap;
        $bucket = self::$policyInstanceCache[$request] ?? [];
        $cacheKey = 'explicit:'.$policyClass;

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $resolved = Container::getInstance()->make($policyClass);
        $instance = is_object($resolved) ? $resolved : null;
        $bucket[$cacheKey] = $instance;
        self::$policyInstanceCache[$request] = $bucket;

        return $instance;
    }

    private static function resolveGatePolicy(Request $request, string $modelClass): ?object
    {
        self::$policyInstanceCache ??= new WeakMap;
        $bucket = self::$policyInstanceCache[$request] ?? [];
        $cacheKey = 'gate:'.$modelClass;

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $policy = Gate::getPolicyFor($modelClass);
        $instance = is_object($policy) ? $policy : null;
        $bucket[$cacheKey] = $instance;
        self::$policyInstanceCache[$request] = $bucket;

        return $instance;
    }

    private static function invokePolicyBefore(object $policy, mixed $user, string $ability): mixed
    {
        $meta = self::resolvePolicyBeforeMeta($policy::class);

        if (! $meta['exists']) {
            return null;
        }

        if ($user === null && ! $meta['firstAllowsNull']) {
            return null;
        }

        return $policy->before($user, $ability);
    }

    private static function invokePolicyMethodRaw(
        object $policy,
        string $ability,
        mixed $user,
        mixed $model,
        ?string $modelClass,
        mixed $extraArg = null,
    ): mixed {
        $meta = self::resolvePolicyMethodMeta($policy::class, $ability);

        if ($meta['paramCount'] === 0) {
            return $policy->{$ability}();
        }

        if ($user === null && ! $meta['firstAllowsNull']) {
            return false;
        }

        if ($meta['paramCount'] >= 3 && $extraArg !== null) {
            if ($model === null && $meta['secondIsClassParam'] && ! $meta['secondAllowsNull']) {
                return false;
            }

            $arg2 = ($model === null && $meta['secondIsClassParam'] && $meta['secondAllowsNull'])
                ? null
                : ($model ?? $modelClass);

            if ($arg2 !== null || $meta['secondAllowsNull']) {
                return $policy->{$ability}($user, $arg2, $extraArg);
            }

            return false;
        }

        if ($extraArg === null && $meta['requiredParams'] >= 3) {
            return false;
        }

        if ($meta['paramCount'] >= 2) {
            if ($model === null && $meta['secondIsClassParam']) {
                if (! $meta['secondAllowsNull']) {
                    return false;
                }

                $arg2 = null;
            } else {
                $arg2 = $model ?? $modelClass;

                if ($arg2 === null && ! $meta['secondAllowsNull']) {
                    return false;
                }
            }

            return $policy->{$ability}($user, $arg2);
        }

        return $policy->{$ability}($user);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectBreakGlassSchemaPolicy(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $ability,
        string $columnKey,
    ): array {
        [$modelClass, $failed] = self::resolveModelClass($table);

        if ($failed) {
            return ['allowed' => false, 'message' => null];
        }

        $user = $request->user();
        $policy = self::resolvePolicyInstance($request, $config, $modelClass);

        if ($policy !== null) {
            $meta = self::resolvePolicyMethodMeta($policy::class, $ability);

            if ($meta['exists']) {
                $before = self::evaluateBreakGlassPolicyBefore($policy, $user, $ability);

                if ($before !== null) {
                    return $before;
                }

                if ($user === null && ! $meta['firstAllowsNull']) {
                    return ['allowed' => false, 'message' => null];
                }

                if ($meta['requiredParams'] >= 2 && ! $meta['secondIsBuiltinString']) {
                    return ['allowed' => true, 'message' => null];
                }

                return self::normalizeBreakGlassPolicyResult(
                    self::invokeBreakGlassPolicyMethod($policy, $ability, $user, null, $modelClass, $columnKey),
                );
            }
        }

        if (! Gate::has($ability)) {
            return ['allowed' => false, 'message' => null];
        }

        $gateMeta = self::inspectGateAbilityParameters($ability);

        if ($gateMeta['requires_row']) {
            return ['allowed' => true, 'message' => null];
        }

        if ($gateMeta['second_is_string']) {
            return self::inspectGateAbility($user, $ability, [$columnKey]);
        }

        return self::inspectGateAbility($user, $ability, null);
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{allowed: bool, message: ?string}
     */
    private static function inspectBreakGlassRowPolicy(
        Request $request,
        TableConfig $config,
        AbstractTable $table,
        string $ability,
        mixed $row,
        string $columnKey,
    ): array {
        if ($row instanceof Model) {
            $modelClass = $row::class;
        } else {
            [$modelClass, $failed] = self::resolveModelClass($table);

            if ($failed) {
                return ['allowed' => false, 'message' => null];
            }
        }

        $user = $request->user();
        $policy = self::resolvePolicyInstance($request, $config, $modelClass);

        if ($policy !== null) {
            $meta = self::resolvePolicyMethodMeta($policy::class, $ability);

            if ($meta['exists']) {
                $before = self::evaluateBreakGlassPolicyBefore($policy, $user, $ability);

                if ($before !== null) {
                    return $before;
                }

                return self::normalizeBreakGlassPolicyResult(
                    self::invokeBreakGlassPolicyMethod($policy, $ability, $user, $row, $modelClass, $columnKey),
                );
            }
        }

        if (! Gate::has($ability)) {
            return ['allowed' => false, 'message' => null];
        }

        $gateMeta = self::inspectGateAbilityParameters($ability);

        if (! $gateMeta['requires_row'] && $gateMeta['second_is_string']) {
            return self::inspectGateAbility($user, $ability, [$columnKey]);
        }

        return $gateMeta['requires_row']
            ? self::inspectGateAbility($user, $ability, [$row, $columnKey])
            : self::inspectGateAbility($user, $ability, null);
    }

    /**
     * @return array{allowed: bool, message: ?string}|null
     */
    private static function evaluateBreakGlassPolicyBefore(object $policy, mixed $user, string $ability): ?array
    {
        if (! self::resolvePolicyBeforeMeta($policy::class)['exists']) {
            return null;
        }

        $before = self::invokePolicyBefore($policy, $user, $ability);

        if (is_bool($before)) {
            return ['allowed' => $before, 'message' => null];
        }

        if ($before instanceof AccessResponse) {
            return self::normalizeAccessResponse($before);
        }

        return null;
    }

    private static function invokeBreakGlassPolicyMethod(
        object $policy,
        string $ability,
        mixed $user,
        mixed $model,
        ?string $modelClass,
        string $columnKey,
    ): mixed {
        $meta = self::resolvePolicyMethodMeta($policy::class, $ability);

        if ($meta['paramCount'] === 0) {
            return $policy->{$ability}();
        }

        if ($user === null && ! $meta['firstAllowsNull']) {
            return false;
        }

        if ($meta['paramCount'] === 1) {
            return $policy->{$ability}($user);
        }

        if ($meta['secondIsBuiltinString']) {
            return $policy->{$ability}($user, $columnKey);
        }

        if ($model === null && $meta['secondAllowsNull']) {
            $arg2 = null;
        } elseif ($model === null && $meta['secondIsClassParam']) {
            if (! $meta['secondAllowsNull']) {
                return false;
            }

            $arg2 = null;
        } else {
            $arg2 = $model ?? $modelClass;

            if ($arg2 === null && ! $meta['secondAllowsNull']) {
                return false;
            }
        }

        if ($meta['paramCount'] >= 3) {
            return $policy->{$ability}($user, $arg2, $columnKey);
        }

        return $policy->{$ability}($user, $arg2);
    }

    /**
     * @return array{allowed: bool, message: ?string}
     */
    private static function normalizeBreakGlassPolicyResult(mixed $raw): array
    {
        if ($raw instanceof AccessResponse) {
            return self::normalizeAccessResponse($raw);
        }

        return ['allowed' => (bool) $raw, 'message' => null];
    }

    /**
     * @return array{requires_row: bool, second_is_string: bool}
     */
    private static function inspectGateAbilityParameters(string $ability): array
    {
        $gate = Gate::getFacadeRoot();

        if (! is_object($gate) || ! method_exists($gate, 'abilities')) {
            return ['requires_row' => true, 'second_is_string' => false];
        }

        $abilities = $gate->abilities();
        $callback = $abilities[$ability] ?? null;

        if (! $callback instanceof Closure) {
            return ['requires_row' => true, 'second_is_string' => false];
        }

        $params = (new ReflectionFunction($callback))->getParameters();

        if (count($params) < 2) {
            return ['requires_row' => false, 'second_is_string' => false];
        }

        $secondType = $params[1]->getType();

        if ($secondType instanceof ReflectionNamedType && $secondType->isBuiltin() && $secondType->getName() === 'string') {
            return ['requires_row' => false, 'second_is_string' => true];
        }

        return ['requires_row' => true, 'second_is_string' => false];
    }

    /**
     * @param  AbstractTable<mixed>  $table
     * @return array{0: ?string, 1: bool}
     */
    private static function resolveModelClass(AbstractTable $table): array
    {
        self::$modelClassCache ??= new WeakMap;

        if (isset(self::$modelClassCache[$table])) {
            return self::$modelClassCache[$table];
        }

        if ($table->dataSource() !== null) {
            return self::$modelClassCache[$table] = [null, false];
        }

        try {
            return self::$modelClassCache[$table] = [$table->query()->getModel()::class, false];
        } catch (Throwable) {
            return self::$modelClassCache[$table] = [null, true];
        }
    }
}
