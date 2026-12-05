<?php

declare(strict_types=1);

namespace Tabula\Drivers\Preferences;

use Illuminate\Http\Request;
use Tabula\Contracts\PreferenceStore;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\SavedViewData;

/**
 * Client-side localStorage preference driver (server methods are non-persistent no-ops).
 */
final class ClientPreferenceStore implements PreferenceStore
{
    public function __construct(
        private readonly string $storagePrefix = 'tabula',
    ) {}

    public function storagePrefix(): string
    {
        return $this->storagePrefix;
    }

    public function isServerBacked(): bool
    {
        return false;
    }

    public function getPreferences(Request $request, string $tableName): ?ColumnPreferences
    {
        return null;
    }

    public function savePreferences(Request $request, string $tableName, ColumnPreferences $preferences): void {}

    public function resetPreferences(Request $request, string $tableName): void {}

    public function listViews(Request $request, string $tableName): array
    {
        return [];
    }

    public function createView(Request $request, string $tableName, SavedViewData $view): SavedViewData
    {
        return $view;
    }

    public function updateView(Request $request, string $tableName, string $viewId, SavedViewData $view): SavedViewData
    {
        return $view;
    }

    public function deleteView(Request $request, string $tableName, string $viewId): void {}
}
