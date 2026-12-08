<?php

declare(strict_types=1);

namespace Tabula\Drivers\Preferences;

use BackedEnum;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\Contracts\PreferenceStore;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\SavedViewData;
use Traversable;
use UnitEnum;
use WeakMap;

/**
 * Database-backed preference and shared/locked saved view driver with tenant scoping and guest auto-disablement.
 */
final class DatabasePreferenceStore implements PreferenceStore
{
    /** @var WeakMap<Request, array<string, list<SavedViewData>>>|null */
    private static ?WeakMap $viewsRequestCache = null;

    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $preferencesTable = 'tabula_user_preferences',
        private readonly string $viewsTable = 'tabula_saved_views',
        private readonly mixed $scopeResolver = null,
    ) {}

    public static function flushRequestCache(?Request $request = null): void
    {
        if (self::$viewsRequestCache === null) {
            return;
        }

        if ($request === null) {
            self::$viewsRequestCache = null;

            return;
        }

        unset(self::$viewsRequestCache[$request]);
    }

    public function isServerBacked(): bool
    {
        return true;
    }

    public function resolveTenantScope(Request $request): ?string
    {
        $resolver = $this->scopeResolver;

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

        if ($value instanceof BackedEnum) {
            $value = (string) $value->value;
        } elseif ($value instanceof UnitEnum) {
            $value = $value->name;
        } elseif (is_scalar($value)) {
            $value = (string) $value;
        } else {
            return null;
        }

        return $value !== '' ? $value : null;
    }

    public function getPreferences(Request $request, string $tableName): ?ColumnPreferences
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return null;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->db()->table($this->preferencesTable)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($query, $tenantScope);

        $row = $query->first();

        if ($row === null) {
            return null;
        }

        $decoded = $this->decodeJson($row->preferences ?? null);

        if (! is_array($decoded)) {
            return null;
        }

        return ColumnPreferences::fromArray($decoded, (int) ($row->schema_version ?? 1));
    }

    public function savePreferences(Request $request, string $tableName, ColumnPreferences $preferences): void
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);
        $now = now();
        $encoded = json_encode($preferences->toStorageArray(), JSON_THROW_ON_ERROR);

        $persist = function () use ($tableName, $ownerType, $ownerId, $tenantScope, $preferences, $encoded, $now): void {
            $this->db()->transaction(function () use ($tableName, $ownerType, $ownerId, $tenantScope, $preferences, $encoded, $now): void {
                $query = $this->db()->table($this->preferencesTable)
                    ->where('table_name', $tableName)
                    ->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId);
                $this->applyTenantScope($query, $tenantScope);

                $rows = $query->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();

                if ($rows->isNotEmpty()) {
                    $duplicateIds = $rows->skip(1)->pluck('id')->all();

                    if ($duplicateIds !== []) {
                        $this->db()->table($this->preferencesTable)
                            ->whereIn('id', $duplicateIds)
                            ->delete();
                    }

                    $this->db()->table($this->preferencesTable)
                        ->where('id', $rows->first()->id)
                        ->update([
                            'schema_version' => $preferences->schemaVersion,
                            'preferences' => $encoded,
                            'updated_at' => $now,
                        ]);

                    return;
                }

                $this->db()->table($this->preferencesTable)->insert([
                    'id' => (string) Str::ulid(),
                    'table_name' => $tableName,
                    'owner_type' => $ownerType,
                    'owner_id' => $ownerId,
                    'tenant_scope' => $tenantScope,
                    'schema_version' => $preferences->schemaVersion,
                    'preferences' => $encoded,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        };

        if ($tenantScope === null && Container::getInstance()->bound('cache')) {
            Cache::lock("tabula:upsert:{$tableName}:{$ownerType}:{$ownerId}", 5)->block(3, $persist);

            return;
        }

        $persist();
    }

    public function resetPreferences(Request $request, string $tableName): void
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->db()->table($this->preferencesTable)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($query, $tenantScope);

        $query->delete();
    }

    public function listViews(Request $request, string $tableName): array
    {
        $user = $request->user();
        $owner = $this->resolveOwner($request);

        if ($user === null || $owner === null) {
            return [];
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        self::$viewsRequestCache ??= new WeakMap;
        $cacheKey = $this->viewsCachePrefix($tableName)."{$ownerType}:{$ownerId}\0".($tenantScope ?? '');
        $bucket = self::$viewsRequestCache[$request] ?? [];

        if (array_key_exists($cacheKey, $bucket)) {
            return $bucket[$cacheKey];
        }

        $query = $this->db()->table($this->viewsTable)
            ->where('table_name', $tableName);
        $this->applyTenantScope($query, $tenantScope);

        $query->where(static function (Builder $nested) use ($ownerType, $ownerId): void {
            $nested->where(static function (Builder $own) use ($ownerType, $ownerId): void {
                $own->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId);
            })->orWhere('is_shared', true);
        });

        $rows = $query->orderBy('created_at')->orderBy('id')->get();
        $views = [];
        $userTeamIds = null;

        foreach ($rows as $row) {
            $isOwner = (string) $row->owner_type === $ownerType && (string) $row->owner_id === $ownerId;
            $isShared = (bool) ($row->is_shared ?? false);

            if (! $isOwner && ! $isShared) {
                continue;
            }

            $visibility = $this->decodeVisibilityMetadata($row);

            if (! $this->isRowVisibleToUser($row, $user, $ownerType, $ownerId, $visibility, $userTeamIds)) {
                continue;
            }

            $views[] = $this->hydrateView($row, $ownerType, $ownerId, visibility: $visibility);
        }

        $bucket = self::$viewsRequestCache[$request] ?? [];
        $bucket[$cacheKey] = $views;
        self::$viewsRequestCache[$request] = $bucket;

        return $views;
    }

    public function createView(Request $request, string $tableName, SavedViewData $view): SavedViewData
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return $view;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);
        $id = $view->id !== '' ? $view->id : (string) Str::ulid();
        $now = now();

        $this->db()->transaction(function () use ($id, $tableName, $ownerType, $ownerId, $tenantScope, $view, $now): void {
            if ($view->isDefault) {
                $clear = $this->db()->table($this->viewsTable)
                    ->where('table_name', $tableName)
                    ->where('owner_type', $ownerType)
                    ->where('owner_id', $ownerId)
                    ->where('is_default', true);
                $this->applyTenantScope($clear, $tenantScope);
                $clear->update(['is_default' => false, 'updated_at' => $now]);
            }

            $this->db()->table($this->viewsTable)->insert([
                'id' => $id,
                'table_name' => $tableName,
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'tenant_scope' => $tenantScope,
                'schema_version' => $view->schemaVersion,
                'name' => $view->name,
                'group' => $view->group,
                'is_shared' => $view->isShared,
                'is_locked' => $view->isLocked,
                'visible_to_roles' => $this->encodeNullableJson($view->visibleToRoles),
                'shared_with_users' => $this->encodeNullableJson($view->sharedWithUsers),
                'shared_with_teams' => $this->encodeNullableJson($view->sharedWithTeams),
                'is_default' => $view->isDefault,
                'state' => json_encode($view->state, JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $this->invalidateRequestViewsCache($request, $tableName);

        return new SavedViewData(
            id: $id,
            name: $view->name,
            group: $view->group,
            isPreset: false,
            isShared: $view->isShared,
            isLocked: $view->isLocked,
            isPinned: $view->isPinned,
            isDefault: $view->isDefault,
            canEdit: $view->canEdit,
            state: $view->state,
            schemaVersion: $view->schemaVersion,
            ownerType: $ownerType,
            ownerId: $ownerId,
            tenantScope: $tenantScope,
            visibleToRoles: $view->visibleToRoles,
            sharedWithUsers: $view->sharedWithUsers,
            sharedWithTeams: $view->sharedWithTeams,
        );
    }

    public function updateView(Request $request, string $tableName, string $viewId, SavedViewData $view): SavedViewData
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return $view;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);
        $now = now();

        /** @var array{0: object, 1: bool, 2: bool} $outcome */
        $outcome = $this->db()->transaction(function () use ($tableName, $viewId, $ownerType, $ownerId, $tenantScope, $view, $now): array {
            $lookup = $this->db()->table($this->viewsTable)
                ->where('id', $viewId)
                ->where('table_name', $tableName);
            $this->applyTenantScope($lookup, $tenantScope);
            $existing = $lookup->lockForUpdate()->first();

            if ($existing === null) {
                throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
            }

            $rowOwnerType = (string) $existing->owner_type;
            $rowOwnerId = (string) $existing->owner_id;
            $isOwner = $rowOwnerType === $ownerType && $rowOwnerId === $ownerId;
            $effectiveIsDefault = $isOwner ? $view->isDefault : (bool) ($existing->is_default ?? false);

            if ($isOwner && $effectiveIsDefault) {
                $clear = $this->db()->table($this->viewsTable)
                    ->where('table_name', $tableName)
                    ->where('owner_type', $rowOwnerType)
                    ->where('owner_id', $rowOwnerId)
                    ->where('id', '!=', $viewId)
                    ->where('is_default', true);
                $this->applyTenantScope($clear, $tenantScope);
                $clear->update(['is_default' => false, 'updated_at' => $now]);
            }

            $this->db()->table($this->viewsTable)
                ->where('id', $viewId)
                ->update([
                    'schema_version' => $view->schemaVersion,
                    'name' => $view->name,
                    'group' => $view->group,
                    'is_shared' => $view->isShared,
                    'is_locked' => $view->isLocked,
                    'visible_to_roles' => $this->encodeNullableJson($view->visibleToRoles),
                    'shared_with_users' => $this->encodeNullableJson($view->sharedWithUsers),
                    'shared_with_teams' => $this->encodeNullableJson($view->sharedWithTeams),
                    'is_default' => $effectiveIsDefault,
                    'state' => json_encode($view->state, JSON_THROW_ON_ERROR),
                    'updated_at' => $now,
                ]);

            return [$existing, $isOwner, $effectiveIsDefault];
        });

        $this->invalidateRequestViewsCache($request, $tableName);

        [$existingRow, $isOwner, $effectiveIsDefault] = $outcome;

        return new SavedViewData(
            id: $viewId,
            name: $view->name,
            group: $view->group,
            isPreset: false,
            isShared: $view->isShared,
            isLocked: $view->isLocked,
            isPinned: $view->isPinned,
            isDefault: $isOwner && $effectiveIsDefault,
            canEdit: $view->canEdit,
            state: $view->state,
            schemaVersion: $view->schemaVersion,
            ownerType: (string) $existingRow->owner_type,
            ownerId: (string) $existingRow->owner_id,
            tenantScope: $tenantScope,
            visibleToRoles: $view->visibleToRoles,
            sharedWithUsers: $view->sharedWithUsers,
            sharedWithTeams: $view->sharedWithTeams,
        );
    }

    public function deleteView(Request $request, string $tableName, string $viewId): void
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return;
        }

        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->db()->table($this->viewsTable)
            ->where('id', $viewId)
            ->where('table_name', $tableName);
        $this->applyTenantScope($query, $tenantScope);

        $deleted = $query->delete();

        if ($deleted === 0) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $this->invalidateRequestViewsCache($request, $tableName);
    }

    public function countOwnedViews(Request $request, string $tableName): int
    {
        $owner = $this->resolveOwner($request);

        if ($owner === null) {
            return 0;
        }

        [$ownerType, $ownerId] = $owner;
        $tenantScope = $this->resolveTenantScope($request);

        $query = $this->db()->table($this->viewsTable)
            ->where('table_name', $tableName)
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId);
        $this->applyTenantScope($query, $tenantScope);

        return $query->count();
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function resolveOwner(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        $ownerType = $user instanceof Model ? $user->getMorphClass() : $user::class;
        $identifier = $user->getAuthIdentifier();

        if (! is_scalar($identifier) || (string) $identifier === '') {
            return null;
        }

        return [$ownerType, (string) $identifier];
    }

    private function applyTenantScope(Builder $query, ?string $tenantScope): void
    {
        if ($tenantScope === null) {
            $query->whereNull('tenant_scope');
        } else {
            $query->where('tenant_scope', $tenantScope);
        }
    }

    private function viewsCachePrefix(string $tableName): string
    {
        return ($this->connection ?? '')."\0".$this->viewsTable."\0{$tableName}\0";
    }

    private function invalidateRequestViewsCache(Request $request, string $tableName): void
    {
        if (self::$viewsRequestCache === null || ! isset(self::$viewsRequestCache[$request])) {
            return;
        }

        $prefix = $this->viewsCachePrefix($tableName);
        $bucket = self::$viewsRequestCache[$request];

        foreach (array_keys($bucket) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($bucket[$key]);
            }
        }

        if ($bucket === []) {
            unset(self::$viewsRequestCache[$request]);
        } else {
            self::$viewsRequestCache[$request] = $bucket;
        }
    }

    /**
     * @return array{roles: list<string>, users: list<string>, teams: list<string>}
     */
    private function decodeVisibilityMetadata(object $row): array
    {
        return [
            'roles' => $this->decodeStringList($row->visible_to_roles ?? null),
            'users' => $this->decodeStringList($row->shared_with_users ?? null),
            'teams' => $this->decodeStringList($row->shared_with_teams ?? null),
        ];
    }

    /**
     * @param  array{roles: list<string>, users: list<string>, teams: list<string>}|null  $visibility
     * @param  list<string>|null  $userTeamIds
     */
    private function isRowVisibleToUser(
        object $row,
        mixed $user,
        string $ownerType,
        string $ownerId,
        ?array $visibility = null,
        ?array &$userTeamIds = null,
    ): bool {
        if ((string) $row->owner_type === $ownerType && (string) $row->owner_id === $ownerId) {
            return true;
        }

        if (! (bool) ($row->is_shared ?? false)) {
            return false;
        }

        $visibility ??= $this->decodeVisibilityMetadata($row);
        $roles = $visibility['roles'];
        $users = $visibility['users'];
        $teams = $visibility['teams'];

        if ($roles === [] && $users === [] && $teams === []) {
            return true;
        }

        if ($users !== [] && in_array($ownerId, $users, true)) {
            return true;
        }

        if ($teams !== []) {
            $userTeamIds ??= $this->extractUserTeamIds($user);

            if (array_intersect($userTeamIds, $teams) !== []) {
                return true;
            }
        }

        if ($roles !== [] && $this->userHasAnyRole($user, $roles)) {
            return true;
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function extractUserTeamIds(mixed $user): array
    {
        $teamIds = [];

        if (is_object($user)) {
            $currentTeam = $user->currentTeam ?? null;

            if ($currentTeam instanceof Model) {
                $teamIds[] = (string) $currentTeam->getKey();
            } elseif (is_object($currentTeam) && isset($currentTeam->id) && is_scalar($currentTeam->id)) {
                $teamIds[] = (string) $currentTeam->id;
            }

            if (isset($user->team_id) && is_scalar($user->team_id)) {
                $teamIds[] = (string) $user->team_id;
            }

            $teamsAttr = $user->teams ?? null;

            if ($teamsAttr instanceof Traversable || is_array($teamsAttr)) {
                foreach ($teamsAttr as $team) {
                    if ($team instanceof Model) {
                        $teamIds[] = (string) $team->getKey();
                    } elseif (is_object($team) && isset($team->id) && is_scalar($team->id)) {
                        $teamIds[] = (string) $team->id;
                    } elseif (is_scalar($team)) {
                        $teamIds[] = (string) $team;
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($teamIds, static fn (string $v): bool => $v !== '')));
    }

    /**
     * @param  list<string>  $allowedRoles
     */
    private function userHasAnyRole(mixed $user, array $allowedRoles): bool
    {
        if (is_object($user) && method_exists($user, 'hasRole')) {
            foreach ($allowedRoles as $role) {
                if ((bool) $user->hasRole($role)) {
                    return true;
                }
            }
        }

        $userRoles = [];

        if (is_object($user)) {
            $singleRole = $user->role ?? null;

            if ($singleRole instanceof BackedEnum) {
                $userRoles[] = (string) $singleRole->value;
            } elseif ($singleRole instanceof UnitEnum) {
                $userRoles[] = $singleRole->name;
            } elseif (is_scalar($singleRole)) {
                $userRoles[] = (string) $singleRole;
            }

            $rolesAttr = $user->roles ?? null;

            if ($rolesAttr instanceof Traversable || is_array($rolesAttr)) {
                foreach ($rolesAttr as $item) {
                    if ($item instanceof BackedEnum) {
                        $userRoles[] = (string) $item->value;
                    } elseif ($item instanceof UnitEnum) {
                        $userRoles[] = $item->name;
                    } elseif (is_object($item)) {
                        if (isset($item->name) && is_scalar($item->name)) {
                            $userRoles[] = (string) $item->name;
                        } elseif (isset($item->slug) && is_scalar($item->slug)) {
                            $userRoles[] = (string) $item->slug;
                        }
                    } elseif (is_scalar($item)) {
                        $userRoles[] = (string) $item;
                    }
                }
            }
        }

        return array_intersect($userRoles, $allowedRoles) !== [];
    }

    /**
     * @param  array{roles: list<string>, users: list<string>, teams: list<string>}|null  $visibility
     */
    private function hydrateView(
        object $row,
        string $currentOwnerType,
        string $currentOwnerId,
        bool $canManageLocked = false,
        ?array $visibility = null,
    ): SavedViewData {
        $isOwner = (string) $row->owner_type === $currentOwnerType && (string) $row->owner_id === $currentOwnerId;
        $state = $this->decodeJson($row->state ?? null);
        $visibility ??= $this->decodeVisibilityMetadata($row);
        $roles = $visibility['roles'];
        $users = $visibility['users'];
        $teams = $visibility['teams'];
        $isShared = (bool) ($row->is_shared ?? false);
        $isLocked = (bool) ($row->is_locked ?? false);

        return new SavedViewData(
            id: (string) $row->id,
            name: (string) $row->name,
            group: is_string($row->group ?? null) ? $row->group : null,
            isPreset: false,
            isShared: $isShared,
            isLocked: $isLocked,
            isPinned: false,
            isDefault: $isOwner && (bool) ($row->is_default ?? false),
            canEdit: $isOwner || ($isLocked && $canManageLocked),
            state: is_array($state) ? $state : [],
            schemaVersion: (int) ($row->schema_version ?? 1),
            ownerType: (string) $row->owner_type,
            ownerId: (string) $row->owner_id,
            tenantScope: is_string($row->tenant_scope ?? null) ? $row->tenant_scope : null,
            visibleToRoles: $roles !== [] ? $roles : null,
            sharedWithUsers: $users !== [] ? $users : null,
            sharedWithTeams: $teams !== [] ? $teams : null,
        );
    }

    private function decodeJson(mixed $value): mixed
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * @return list<string>
     */
    private function decodeStringList(mixed $value): array
    {
        $decoded = $this->decodeJson($value);

        if (! is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(
            array_map('strval', $decoded),
            static fn (string $v): bool => $v !== '',
        ));
    }

    /**
     * @param  list<string|int>|null  $values
     */
    private function encodeNullableJson(?array $values): ?string
    {
        if ($values === null || $values === []) {
            return null;
        }

        return json_encode(array_values($values), JSON_THROW_ON_ERROR);
    }

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
