<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Tables\AnalyticsAndIngestionOrdersTable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Provides Inertia props and analytics/ingestion summary telemetry for /demo/analytics-and-ingestion.
 */
final class DemoAnalyticsAndIngestionController extends Controller
{
    private const string TABLE_NAME = 'analytics_ingestion_orders';

    /**
     * @return array{analyticsSummary: array<string, mixed>}
     */
    public function extraProps(Request $request): array
    {
        return [
            'analyticsSummary' => $this->summary(),
        ];
    }

    /**
     * @return array{
     *     seeded_documents_orders_count: int,
     *     seeded_documents_files_count: int,
     *     mapping_profiles: list<array<string, mixed>>,
     *     ingestion_pipeline: array<string, mixed>,
     * }
     */
    public function summary(): array
    {
        $ordersWithDocs = Order::query()
            ->whereNotNull('documents')
            ->get(['id', 'documents']);

        $seededDocumentsOrdersCount = 0;
        $seededDocumentsFilesCount = 0;

        foreach ($ordersWithDocs as $order) {
            $docs = is_array($order->documents) ? $order->documents : [];

            if ($docs !== []) {
                $seededDocumentsOrdersCount++;
                $seededDocumentsFilesCount += count($docs);
            }
        }

        $mappingProfiles = [];

        if (Schema::hasTable('tabula_import_mapping_profiles')) {
            $rows = DB::table('tabula_import_mapping_profiles')
                ->where('table_name', self::TABLE_NAME)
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

        $ingestionConfig = app(AnalyticsAndIngestionOrdersTable::class)
            ->import()
            ?->getIngestionConfig();

        return [
            'seeded_documents_orders_count' => $seededDocumentsOrdersCount,
            'seeded_documents_files_count' => $seededDocumentsFilesCount,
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
                'command' => 'php artisan tabula:run-import-ingestion --table=analytics_ingestion_orders --dry-run',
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
