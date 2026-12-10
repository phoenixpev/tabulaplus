<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tables\Relationships\RelationshipsLabelsTable;
use App\Tables\Relationships\RelationshipsNestedProductsTable;
use App\Tables\Relationships\RelationshipsNotesTable;
use App\Tables\Relationships\RelationshipsXlsxModesTable;
use Illuminate\Http\Request;

/**
 * Provides multi-table Inertia props for /demo/relationships (including FEAT-11 XLSX modes).
 */
final class DemoRelationshipsController extends Controller
{
    /**
     * @return array<string, mixed>
     */
    public function extraProps(Request $request): array
    {
        return [
            'notesTable' => app(RelationshipsNotesTable::class)->toInertiaProp($request),
            'labelsTable' => app(RelationshipsLabelsTable::class)->toInertiaProp($request),
            'nestedProductsTable' => app(RelationshipsNestedProductsTable::class)->toInertiaProp($request),
            'relationshipsXlsxModesTable' => app(RelationshipsXlsxModesTable::class)->toInertiaProp($request),
        ];
    }
}
