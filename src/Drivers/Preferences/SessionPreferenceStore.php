<?php

declare(strict_types=1);

namespace Tabula\Drivers\Preferences;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tabula\Contracts\PreferenceStore;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\SavedViewData;

/**
 * Session-backed preference and personal saved view driver supporting authenticated and session-guest users.
 */
final class SessionPreferenceStore implements PreferenceStore
{
    public function __construct(
        private readonly string $keyPrefix = 'tabula.prefs',
    ) {}

    public function isServerBacked(): bool
    {
        return true;
    }

    public function getPreferences(Request $request, string $tableName): ?ColumnPreferences
    {
        if (! $request->hasSession()) {
            return null;
        }

        $stored = $request->session()->get($this->prefsKey($tableName));

        if (! is_array($stored)) {
            return null;
        }

        $version = isset($stored['schema_version']) && is_numeric($stored['schema_version'])
            ? (int) $stored['schema_version']
            : 1;
        $data = isset($stored['preferences']) && is_array($stored['preferences'])
            ? $stored['preferences']
            : $stored;

        return ColumnPreferences::fromArray($data, $version);
    }

    public function savePreferences(Request $request, string $tableName, ColumnPreferences $preferences): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->put($this->prefsKey($tableName), [
            'schema_version' => $preferences->schemaVersion,
            'preferences' => $preferences->toStorageArray(),
        ]);
    }

    public function resetPreferences(Request $request, string $tableName): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->forget($this->prefsKey($tableName));
    }

    public function listViews(Request $request, string $tableName): array
    {
        if (! $request->hasSession()) {
            return [];
        }

        $raw = $request->session()->get($this->viewsKey($tableName), []);

        if (! is_array($raw)) {
            return [];
        }

        $views = [];
        [$ownerType, $ownerId] = $this->resolveOwner($request);

        foreach ($raw as $entry) {
            if (! is_array($entry) || ! is_string($entry['id'] ?? null) || ! is_string($entry['name'] ?? null)) {
                continue;
            }

            $views[] = new SavedViewData(
                id: $entry['id'],
                name: $entry['name'],
                group: is_string($entry['group'] ?? null) ? $entry['group'] : null,
                isPreset: false,
                isShared: false,
                isLocked: false,
                isPinned: (bool) ($entry['is_pinned'] ?? false),
                isDefault: (bool) ($entry['is_default'] ?? false),
                canEdit: true,
                state: is_array($entry['state'] ?? null) ? $entry['state'] : [],
                schemaVersion: isset($entry['schema_version']) && is_numeric($entry['schema_version'])
                    ? (int) $entry['schema_version']
                    : 1,
                ownerType: $ownerType,
                ownerId: $ownerId,
            );
        }

        return $views;
    }

    public function createView(Request $request, string $tableName, SavedViewData $view): SavedViewData
    {
        if (! $request->hasSession()) {
            return $view;
        }

        [$ownerType, $ownerId] = $this->resolveOwner($request);
        $views = $this->listViews($request, $tableName);
        $id = $view->id !== '' ? $view->id : (string) Str::ulid();

        if ($view->isDefault) {
            $views = array_map(static fn (SavedViewData $item): SavedViewData => new SavedViewData(
                id: $item->id,
                name: $item->name,
                group: $item->group,
                isPreset: false,
                isShared: false,
                isLocked: false,
                isPinned: $item->isPinned,
                isDefault: false,
                canEdit: true,
                state: $item->state,
                schemaVersion: $item->schemaVersion,
                ownerType: $ownerType,
                ownerId: $ownerId,
            ), $views);
        }

        $created = new SavedViewData(
            id: $id,
            name: $view->name,
            group: $view->group,
            isPreset: false,
            isShared: false,
            isLocked: false,
            isPinned: $view->isPinned,
            isDefault: $view->isDefault,
            canEdit: true,
            state: $view->state,
            schemaVersion: $view->schemaVersion,
            ownerType: $ownerType,
            ownerId: $ownerId,
        );

        $views[] = $created;
        $this->persistViews($request, $tableName, $views);

        return $created;
    }

    public function updateView(Request $request, string $tableName, string $viewId, SavedViewData $view): SavedViewData
    {
        if (! $request->hasSession()) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        [$ownerType, $ownerId] = $this->resolveOwner($request);
        $views = $this->listViews($request, $tableName);
        $foundIndex = null;

        foreach ($views as $idx => $existing) {
            if ($existing->id === $viewId) {
                $foundIndex = $idx;

                break;
            }
        }

        if ($foundIndex === null) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        if ($view->isDefault) {
            foreach ($views as $idx => $item) {
                if ($idx !== $foundIndex && $item->isDefault) {
                    $views[$idx] = new SavedViewData(
                        id: $item->id,
                        name: $item->name,
                        group: $item->group,
                        isPreset: false,
                        isShared: false,
                        isLocked: false,
                        isPinned: $item->isPinned,
                        isDefault: false,
                        canEdit: true,
                        state: $item->state,
                        schemaVersion: $item->schemaVersion,
                        ownerType: $ownerType,
                        ownerId: $ownerId,
                    );
                }
            }
        }

        $updated = new SavedViewData(
            id: $viewId,
            name: $view->name,
            group: $view->group,
            isPreset: false,
            isShared: false,
            isLocked: false,
            isPinned: $view->isPinned,
            isDefault: $view->isDefault,
            canEdit: true,
            state: $view->state,
            schemaVersion: $view->schemaVersion,
            ownerType: $ownerType,
            ownerId: $ownerId,
        );

        $views[$foundIndex] = $updated;
        $this->persistViews($request, $tableName, $views);

        return $updated;
    }

    public function deleteView(Request $request, string $tableName, string $viewId): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $views = $this->listViews($request, $tableName);
        $filtered = array_values(array_filter(
            $views,
            static fn (SavedViewData $item): bool => $item->id !== $viewId,
        ));

        if (count($filtered) === count($views)) {
            throw new NotFoundHttpException(trans('tabula::tabula.errors.not_found'));
        }

        $this->persistViews($request, $tableName, $filtered);
    }

    /**
     * @param  list<SavedViewData>  $views
     */
    private function persistViews(Request $request, string $tableName, array $views): void
    {
        $serialized = array_map(static fn (SavedViewData $v): array => [
            'id' => $v->id,
            'name' => $v->name,
            'group' => $v->group,
            'is_pinned' => $v->isPinned,
            'is_default' => $v->isDefault,
            'state' => $v->state,
            'schema_version' => $v->schemaVersion,
        ], $views);

        $request->session()->put($this->viewsKey($tableName), $serialized);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveOwner(Request $request): array
    {
        $user = $request->user();

        if ($user !== null) {
            $identifier = $user->getAuthIdentifier();

            if (is_scalar($identifier) && (string) $identifier !== '') {
                $ownerType = $user instanceof Model ? $user->getMorphClass() : $user::class;

                return [$ownerType, (string) $identifier];
            }

            return [null, null];
        }

        if ($request->hasSession()) {
            $sessionId = $request->session()->getId();

            if ($sessionId !== '') {
                return ['session', $sessionId];
            }
        }

        return [null, null];
    }

    private function prefsKey(string $tableName): string
    {
        return "{$this->keyPrefix}.prefs.{$tableName}";
    }

    private function viewsKey(string $tableName): string
    {
        return "{$this->keyPrefix}.views.{$tableName}";
    }
}
