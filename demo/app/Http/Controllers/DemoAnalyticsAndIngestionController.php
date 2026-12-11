<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\Request;

/**
 * Provides Inertia props and seeded attachment telemetry for /demo/analytics.
 */
final class DemoAnalyticsAndIngestionController extends Controller
{
    /**
     * @return array{analyticsSummary: array<string, int>}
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

        return [
            'seeded_documents_orders_count' => $seededDocumentsOrdersCount,
            'seeded_documents_files_count' => $seededDocumentsFilesCount,
        ];
    }
}
