<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tables\ImportExportOrdersTable;
use App\Tables\Relationships\RelationshipsXlsxModesTable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Provides Inertia props and import mapping profile / ingestion summaries for /demo/import-export.
 */
final class DemoImportExportController extends Controller
{
    /**
     * @return array<string, mixed>
     */
    public function extraProps(Request $request): array
    {
        return [
            'relationshipsXlsxModesTable' => app(RelationshipsXlsxModesTable::class)->toInertiaProp($request),
            'importSummary' => $this->summary(),
        ];
    }

    /**
     * @return array{
     *     mapping_profiles: list<array<string, mixed>>,
     *     ingestion_pipeline: array<string, mixed>,
     * }
     */
    public function summary(): array
    {
        $mappingProfiles = [];

        if (Schema::hasTable('tabula_import_mapping_profiles')) {
            $rows = DB::table('tabula_import_mapping_profiles')
                ->where('table_name', ImportExportOrdersTable::TABLE_NAME)
                ->orderByDesc('is_default')
                ->orderBy('name')
                ->get();

            foreach ($rows as $row) {
                $mappingProfiles[] = [
                    'id' => (string) $row->id,
                    'name' => (string) $row->name,
                    'description' => $row->description !== null ? (string) $row->description : null,
                    'visibility' => (string) $row->visibility,
                    'match_mode' => (string) $row->match_mode,
                    'is_default' => (bool) $row->is_default,
                    'created_at' => $this->formatTimestamp($row->created_at ?? null),
                ];
            }
        }

        $ingestionConfig = app(ImportExportOrdersTable::class)
            ->import()
            ?->getIngestionConfig();

        return [
            'mapping_profiles' => $mappingProfiles,
            'ingestion_pipeline' => [
                'pipeline_key' => $ingestionConfig?->getPipelineKey() ?? 'analytics_orders_erp_dropin',
                'driver' => $ingestionConfig?->getDriver() ?? 'filesystem',
                'disk' => $ingestionConfig?->getDisk() ?? 'local',
                'inbox' => $ingestionConfig?->getInbox() ?? 'tabula/demo-ingestion/inbox',
                'processed' => $ingestionConfig?->getProcessed() ?? 'tabula/demo-ingestion/processed',
                'failed' => $ingestionConfig?->getFailed() ?? 'tabula/demo-ingestion/failed',
                'patterns' => $ingestionConfig?->getPatterns() ?? ['*.csv', '*.xlsx'],
                'profile_id' => $ingestionConfig?->getProfileId() ?? 'preset:erp_orders_csv',
                'command' => 'php artisan tabula:run-import-ingestion --table='.ImportExportOrdersTable::TABLE_NAME.' --dry-run',
            ],
        ];
    }

    private function formatTimestamp(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->toIso8601ZuluString();
    }
}
