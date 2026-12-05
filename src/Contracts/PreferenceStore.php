<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Illuminate\Http\Request;
use Tabula\Views\ColumnPreferences;
use Tabula\Views\SavedViewData;

/**
 * Pluggable persistence driver contract for column preferences and user saved views.
 */
interface PreferenceStore
{
    /**
     * Whether this driver persists data server-side (false for 'null' and 'client').
     */
    public function isServerBacked(): bool;

    public function getPreferences(Request $request, string $tableName): ?ColumnPreferences;

    public function savePreferences(Request $request, string $tableName, ColumnPreferences $preferences): void;

    public function resetPreferences(Request $request, string $tableName): void;

    /**
     * @return list<SavedViewData>
     */
    public function listViews(Request $request, string $tableName): array;

    public function createView(Request $request, string $tableName, SavedViewData $view): SavedViewData;

    public function updateView(Request $request, string $tableName, string $viewId, SavedViewData $view): SavedViewData;

    public function deleteView(Request $request, string $tableName, string $viewId): void;
}
