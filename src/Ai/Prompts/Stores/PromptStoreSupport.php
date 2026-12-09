<?php

declare(strict_types=1);

namespace Tabula\Ai\Prompts\Stores;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Tabula\Ai\Prompts\AiPromptTemplateData;
use Tabula\Support\ScalarNormalizer;
use Traversable;

/**
 * Shared actor identity, tenant-scope, team/role targeting, and record serialization helpers for prompt stores.
 *
 * @internal
 */
final class PromptStoreSupport
{
    /**
     * @return array{0: string, 1: string, 2: ?string}|null
     */
    public static function resolveAuthenticatedOwner(Request $request): ?array
    {
        $user = $request->user();

        if ($user === null) {
            return null;
        }

        $identifier = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->id ?? null);

        if (! is_scalar($identifier) || (string) $identifier === '') {
            return null;
        }

        $ownerType = $user instanceof Model ? $user->getMorphClass() : $user::class;
        $ownerName = is_object($user)
            ? ScalarNormalizer::toNullableString($user->name ?? null, allowBool: false)
            : null;

        if ($ownerName !== null) {
            $ownerName = mb_substr(trim($ownerName), 0, 120);
            $ownerName = $ownerName !== '' ? $ownerName : null;
        }

        return [$ownerType, (string) $identifier, $ownerName];
    }

    /**
     * @return array{0: string, 1: string, 2: ?string}|null
     */
    public static function resolveActorOrSessionOwner(Request $request): ?array
    {
        $authOwner = self::resolveAuthenticatedOwner($request);

        if ($authOwner !== null) {
            return $authOwner;
        }

        if ($request->hasSession()) {
            $sessionId = $request->session()->getId();

            if ($sessionId !== '') {
                return ['session', $sessionId, null];
            }
        }

        return null;
    }

    public static function resolveTenantScope(Request $request, mixed $scopeResolver): ?string
    {
        if ($scopeResolver === null) {
            return null;
        }

        if ($scopeResolver instanceof Closure) {
            $value = $scopeResolver($request);
        } elseif (is_string($scopeResolver) && $scopeResolver !== '') {
            $instance = Container::getInstance()->make($scopeResolver);
            $value = is_callable($instance) ? $instance($request) : null;
        } elseif (is_callable($scopeResolver)) {
            $value = $scopeResolver($request);
        } else {
            $value = null;
        }

        $normalized = ScalarNormalizer::toNullableString($value, allowBool: false);

        return $normalized !== null && $normalized !== '' ? $normalized : null;
    }

    /**
     * @param  list<string>|null  $userTeamIds
     */
    public static function isTemplateVisibleToActor(
        AiPromptTemplateData $template,
        mixed $user,
        ?string $ownerType,
        ?string $ownerId,
        ?array &$userTeamIds = null,
    ): bool {
        if ($ownerType !== null
            && $ownerId !== null
            && $template->ownerType === $ownerType
            && $template->ownerId === $ownerId) {
            return true;
        }

        if ($template->scope !== 'team' || $user === null) {
            return false;
        }

        $roles = $template->visibleToRoles ?? [];
        $users = $template->sharedWithUsers ?? [];
        $teams = $template->sharedWithTeams ?? [];

        if ($roles === [] && $users === [] && $teams === []) {
            return true;
        }

        if ($users !== [] && $ownerId !== null && in_array($ownerId, $users, true)) {
            return true;
        }

        if ($teams !== []) {
            $userTeamIds ??= self::extractUserTeamIds($user);

            if (array_intersect($userTeamIds, $teams) !== []) {
                return true;
            }
        }

        if ($roles !== [] && self::userHasAnyRole($user, $roles)) {
            return true;
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public static function extractUserTeamIds(mixed $user): array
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
    public static function userHasAnyRole(mixed $user, array $allowedRoles): bool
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
            $singleRole = ScalarNormalizer::toNullableString($user->role ?? null, allowBool: false);

            if ($singleRole !== null) {
                $userRoles[] = $singleRole;
            }

            $rolesAttr = $user->roles ?? null;

            if ($rolesAttr instanceof Traversable || is_array($rolesAttr)) {
                foreach ($rolesAttr as $item) {
                    $normalized = ScalarNormalizer::toNullableString($item, allowBool: false);

                    if ($normalized !== null) {
                        $userRoles[] = $normalized;
                    } elseif (is_object($item)) {
                        if (isset($item->name) && is_scalar($item->name)) {
                            $userRoles[] = (string) $item->name;
                        } elseif (isset($item->slug) && is_scalar($item->slug)) {
                            $userRoles[] = (string) $item->slug;
                        }
                    }
                }
            }
        }

        return array_intersect($userRoles, $allowedRoles) !== [];
    }

    /**
     * @return array<string, mixed>
     */
    public static function toStorageRecord(AiPromptTemplateData $template, string $tableName): array
    {
        return [
            'id' => $template->id,
            'table_name' => $tableName,
            'owner_type' => $template->ownerType,
            'owner_id' => $template->ownerId,
            'owner_name' => $template->ownerName,
            'tenant_scope' => $template->tenantScope,
            'scope' => $template->scope,
            'target' => $template->target,
            'title' => $template->title,
            'description' => $template->description,
            'category' => $template->category,
            'merge_mode' => $template->target === 'summarize' ? null : $template->mergeMode,
            'template' => $template->template,
            'parameters' => $template->parameters,
            'is_pinned' => $template->isPinned,
            'visible_to_roles' => $template->visibleToRoles,
            'shared_with_users' => $template->sharedWithUsers,
            'shared_with_teams' => $template->sharedWithTeams,
            'created_at' => $template->createdAt,
            'updated_at' => $template->updatedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public static function fromStorageRecord(array $record): AiPromptTemplateData
    {
        $target = ($record['target'] ?? 'query') === 'summarize' ? 'summarize' : 'query';
        $scope = ($record['scope'] ?? 'personal') === 'team' ? 'team' : 'personal';
        $mergeMode = $record['merge_mode'] ?? null;

        if ($target === 'summarize' || ! in_array($mergeMode, ['merge', 'replace'], true)) {
            $mergeMode = null;
        }

        /** @var list<array<string, mixed>> $parameters */
        $parameters = is_array($record['parameters'] ?? null) ? array_values($record['parameters']) : [];

        return new AiPromptTemplateData(
            id: (string) ($record['id'] ?? ''),
            title: (string) ($record['title'] ?? ''),
            template: (string) ($record['template'] ?? ''),
            target: $target,
            description: is_string($record['description'] ?? null) ? $record['description'] : null,
            category: is_string($record['category'] ?? null) ? $record['category'] : null,
            mergeMode: $mergeMode,
            parameters: $parameters,
            source: 'stored',
            scope: $scope,
            isPinned: (bool) ($record['is_pinned'] ?? false),
            canEdit: false,
            canDelete: false,
            ownerType: is_string($record['owner_type'] ?? null) ? $record['owner_type'] : null,
            ownerId: is_string($record['owner_id'] ?? null) ? $record['owner_id'] : null,
            ownerName: is_string($record['owner_name'] ?? null) ? $record['owner_name'] : null,
            tenantScope: is_string($record['tenant_scope'] ?? null) ? $record['tenant_scope'] : null,
            visibleToRoles: self::normalizeNullableStringList($record['visible_to_roles'] ?? null),
            sharedWithUsers: self::normalizeNullableStringList($record['shared_with_users'] ?? null),
            sharedWithTeams: self::normalizeNullableStringList($record['shared_with_teams'] ?? null),
            createdAt: is_string($record['created_at'] ?? null) ? $record['created_at'] : null,
            updatedAt: is_string($record['updated_at'] ?? null) ? $record['updated_at'] : null,
        );
    }

    /**
     * @return list<string>|null
     */
    public static function normalizeNullableStringList(mixed $value): ?array
    {
        if (! is_array($value) || $value === []) {
            return null;
        }

        $clean = array_values(array_filter(
            array_map('strval', $value),
            static fn (string $v): bool => $v !== '',
        ));

        return $clean !== [] ? $clean : null;
    }
}
