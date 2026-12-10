<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tables\GovernanceApprovalsTable;
use App\Tables\GovernanceOrdersTable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Provides Inertia props and governance/approval telemetry for /demo/governance.
 */
final class DemoGovernanceController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Demo/Governance', [
            'governanceOrdersTable' => app(GovernanceOrdersTable::class)->toInertiaProp($request),
            ...$this->extraProps($request),
        ]);
    }

    /**
     * @return array{
     *     governanceApprovalsTable: array<string, mixed>,
     *     governanceTelemetry: array<string, mixed>,
     * }
     */
    public function extraProps(Request $request): array
    {
        return [
            'governanceApprovalsTable' => app(GovernanceApprovalsTable::class)->toInertiaProp($request),
            'governanceTelemetry' => $this->telemetry(),
        ];
    }

    /**
     * @return array{
     *     export_audits: list<array<string, mixed>>,
     *     export_approvals: list<array<string, mixed>>,
     *     approval_requests: list<array<string, mixed>>,
     *     quota_events_count: int,
     * }
     */
    public function telemetry(): array
    {
        $exportAudits = [];

        if (Schema::hasTable('tabula_export_audits')) {
            $rows = DB::table('tabula_export_audits')
                ->orderByDesc('created_at')
                ->limit(10)
                ->get();

            foreach ($rows as $row) {
                $decodedRedacted = is_string($row->redacted_columns ?? null)
                    ? json_decode($row->redacted_columns, true)
                    : null;

                $redactedList = is_array($decodedRedacted)
                    ? (array_is_list($decodedRedacted)
                        ? array_values(array_map('strval', $decodedRedacted))
                        : array_values(array_map('strval', array_keys($decodedRedacted))))
                    : [];

                $exportAudits[] = [
                    'id' => (string) $row->id,
                    'table_name' => (string) $row->table_name,
                    'actor_id' => (string) $row->actor_id,
                    'format' => (string) $row->format,
                    'status' => (string) $row->status,
                    'row_count' => (int) $row->row_count,
                    'redaction_profile' => $row->redaction_profile !== null ? (string) $row->redaction_profile : null,
                    'redacted_columns' => $redactedList,
                    'reason_code' => $row->reason_code !== null ? (string) $row->reason_code : null,
                    'reason_note' => $row->reason_note !== null ? (string) $row->reason_note : null,
                    'approval_status' => (string) $row->approval_status,
                    'created_at' => $this->formatTimestamp($row->created_at ?? null),
                ];
            }
        }

        $exportApprovals = [];

        if (Schema::hasTable('tabula_export_approvals')) {
            $rows = DB::table('tabula_export_approvals')
                ->orderByDesc('created_at')
                ->limit(10)
                ->get();

            foreach ($rows as $row) {
                $exportApprovals[] = [
                    'id' => (string) $row->id,
                    'table_name' => (string) $row->table_name,
                    'owner_id' => (string) $row->owner_id,
                    'status' => (string) $row->status,
                    'row_count' => (int) $row->row_count,
                    'format' => (string) $row->format,
                    'reason_code' => $row->reason_code !== null ? (string) $row->reason_code : null,
                    'reason_note' => $row->reason_note !== null ? (string) $row->reason_note : null,
                    'decided_by' => $row->decided_by !== null ? (string) $row->decided_by : null,
                    'decision_note' => $row->decision_note !== null ? (string) $row->decision_note : null,
                    'decided_at' => $this->formatTimestamp($row->decided_at ?? null),
                    'expires_at' => (string) ($this->formatTimestamp($row->expires_at ?? null) ?? ''),
                    'created_at' => $this->formatTimestamp($row->created_at ?? null),
                ];
            }
        }

        $approvalRequests = [];

        if (Schema::hasTable('tabula_approval_requests')) {
            $rows = DB::table('tabula_approval_requests')
                ->orderByDesc('submitted_at')
                ->limit(12)
                ->get();

            $stepRows = Schema::hasTable('tabula_approval_steps') && $rows->isNotEmpty()
                ? DB::table('tabula_approval_steps')
                    ->whereIn('approval_request_id', $rows->pluck('id')->all())
                    ->orderByDesc('decided_at')
                    ->get()
                    ->groupBy('approval_request_id')
                : collect();

            foreach ($rows as $row) {
                $steps = $stepRows->get($row->id, collect());
                $latest = $steps->first();

                $approvalRequests[] = [
                    'id' => (string) $row->id,
                    'chain_key' => (string) $row->chain_key,
                    'subject_type' => class_basename((string) $row->subject_type),
                    'subject_id' => (string) $row->subject_id,
                    'status' => (string) $row->status,
                    'current_stage_key' => $row->current_stage_key !== null ? (string) $row->current_stage_key : null,
                    'submitted_by_label' => $row->submitted_by_label !== null ? (string) $row->submitted_by_label : null,
                    'submission_note' => $row->submission_note !== null ? (string) $row->submission_note : null,
                    'stage_due_at' => $this->formatTimestamp($row->stage_due_at ?? null),
                    'steps_count' => $steps->count(),
                    'latest_decision' => $latest !== null ? (string) $latest->decision : null,
                    'created_at' => $this->formatTimestamp($row->created_at ?? null),
                ];
            }
        }

        $quotaEventsCount = Schema::hasTable('tabula_export_quota_events')
            ? (int) DB::table('tabula_export_quota_events')->count()
            : 0;

        return [
            'export_audits' => $exportAudits,
            'export_approvals' => $exportApprovals,
            'approval_requests' => $approvalRequests,
            'quota_events_count' => $quotaEventsCount,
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
