<?php

declare(strict_types=1);

namespace Tabula\Drivers\Preferences;

use Illuminate\Http\Request;
use Tabula\Contracts\PreferenceStore;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\SavedViewData;

/**
 * No-op preference driver disabling persistent preferences and user saved views.
 */
final class NullPreferenceStore implements PreferenceStore
{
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
