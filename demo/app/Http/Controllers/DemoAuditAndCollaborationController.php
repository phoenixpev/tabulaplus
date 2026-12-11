<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Tables\AuditAndCollaborationOrdersTable;
use App\Tables\CollaborationOrdersTable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Provides Inertia telemetry props for /demo/audit (FEAT-36..38) and /demo/collaboration (FEAT-39, FEAT-43).
 */
final class DemoAuditAndCollaborationController extends Controller
{
    /**
     * @return array{auditTelemetry: array<string, mixed>}
     */
    public function auditProps(Request $request): array
    {
        return [
            'auditTelemetry' => $this->auditTelemetry(),
        ];
    }

    /**
     * @return array{collaborationTelemetry: array<string, mixed>}
     */
    public function collaborationProps(Request $request): array
    {
        return [
            'collaborationTelemetry' => $this->collaborationTelemetry(),
        ];
    }

    /**
     * @return array{
     *     change_history_count: int,
     *     recent_change_history: list<array<string, mixed>>,
     *     frozen_snapshots: list<array<string, mixed>>,
     *     pii_reveal_audits: list<array<string, mixed>>,
     * }
     */
    public function auditTelemetry(): array
    {
        $auditTableName = AuditAndCollaborationOrdersTable::TABLE_NAME;
        $changeHistoryCount = 0;
        $recentChangeHistory = [];

        if (Schema::hasTable('tabula_change_history')) {
            $changeHistoryCount = (int) DB::table('tabula_change_history')
                ->where('table_name', $auditTableName)
                ->count();

            $historyRows = DB::table('tabula_change_history')
                ->where('table_name', $auditTableName)
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get();

            foreach ($historyRows as $row) {
                $rawChanges = $this->decodeJsonArray($row->changes ?? null);
                $safeChanges = [];

                foreach ($rawChanges as $change) {
                    if (! is_array($change)) {
                        continue;
                    }

                    $redacted = (bool) ($change['redacted'] ?? false);
                    $field = (string) ($change['field'] ?? '');

                    if ($field === 'tax_id') {
                        $redacted = true;
                    }

                    $safeChanges[] = [
                        'field' => $field,
                        'column_label' => isset($change['label'])
                            ? (string) $change['label']
                            : (isset($change['column_label']) ? (string) $change['column_label'] : null),
                        'redacted' => $redacted,
                        'redacted_label' => $redacted ? (string) ($change['redacted_label'] ?? '[REDACTED]') : null,
                        'old_value' => $redacted ? null : ($change['old'] ?? ($change['old_value'] ?? null)),
                        'new_value' => $redacted ? null : ($change['new'] ?? ($change['new_value'] ?? null)),
                    ];
                }

                $changedFields = array_values(array_map(
                    'strval',
                    $this->decodeJsonArray($row->changed_fields ?? null),
                ));

                $recentChangeHistory[] = [
                    'id' => (string) $row->id,
                    'subject_id' => (string) $row->subject_id,
                    'event' => (string) $row->event,
                    'actor_label' => (string) ($row->actor_label ?? 'System'),
                    'changed_fields' => $changedFields,
                    'changes' => $safeChanges,
                    'reason' => $row->reason !== null ? (string) $row->reason : null,
                    'occurred_at' => $this->formatTimestamp($row->occurred_at ?? null),
                ];
            }
        }

        $frozenSnapshots = [];

        if (Schema::hasTable('tabula_frozen_snapshots')) {
            $snapshotRows = DB::table('tabula_frozen_snapshots')
                ->where('table_name', $auditTableName)
                ->orderByDesc('frozen_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get();

            foreach ($snapshotRows as $row) {
                $rawSignOffs = $this->decodeJsonArray($row->sign_offs ?? null);
                $publicSignOffs = [];

                foreach ($rawSignOffs as $signOff) {
                    if (! is_array($signOff)) {
                        continue;
                    }

                    $publicSignOffs[] = [
                        'id' => (string) ($signOff['id'] ?? ''),
                        'signer_name' => (string) ($signOff['signer_name'] ?? ''),
                        'sign_off_role' => isset($signOff['sign_off_role']) ? (string) $signOff['sign_off_role'] : null,
                        'attestation_note' => isset($signOff['attestation_note']) ? (string) $signOff['attestation_note'] : null,
                        'signed_at' => $this->formatTimestamp($signOff['signed_at'] ?? null),
                    ];
                }

                $signature = is_string($row->signature ?? null) ? $row->signature : '';

                $frozenSnapshots[] = [
                    'id' => (string) $row->id,
                    'period_label' => (string) $row->period_label,
                    'description' => $row->description !== null ? (string) $row->description : null,
                    'status' => (string) $row->status,
                    'frozen_at' => $this->formatTimestamp($row->frozen_at ?? null),
                    'row_count' => (int) $row->row_count,
                    'blob_size_bytes' => (int) $row->blob_size_bytes,
                    'compression' => (string) $row->compression,
                    'masked_mode' => (string) $row->masked_mode,
                    'signing_key_id' => $row->signing_key_id !== null ? (string) $row->signing_key_id : null,
                    'signature_fingerprint' => $signature !== '' ? substr($signature, 0, 16) : null,
                    'created_by_name' => $row->created_by_name !== null ? (string) $row->created_by_name : null,
                    'required_sign_offs' => (int) $row->required_sign_offs,
                    'sign_offs' => $publicSignOffs,
                    'signed_off_at' => $this->formatTimestamp($row->signed_off_at ?? null),
                    'is_permanently_locked' => (bool) $row->is_permanently_locked,
                ];
            }
        }

        $piiRevealAudits = [];

        if (Schema::hasTable('tabula_pii_reveal_audits')) {
            $auditRows = DB::table('tabula_pii_reveal_audits')
                ->where('table_name', $auditTableName)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(10)
                ->get();

            foreach ($auditRows as $row) {
                $piiRevealAudits[] = [
                    'id' => (string) $row->id,
                    'event_type' => (string) $row->event_type,
                    'outcome' => (string) $row->outcome,
                    'column_key' => (string) $row->column_key,
                    'column_label' => $row->column_label !== null ? (string) $row->column_label : null,
                    'actor_id' => (string) $row->actor_id,
                    'actor_identifier' => $row->actor_identifier !== null ? (string) $row->actor_identifier : null,
                    'reason_code' => $row->reason_code !== null ? (string) $row->reason_code : null,
                    'reason_note' => $row->reason_note !== null ? (string) $row->reason_note : null,
                    'ttl_seconds' => (int) $row->ttl_seconds,
                    'granted_at' => $this->formatTimestamp($row->granted_at ?? null),
                    'expires_at' => $this->formatTimestamp($row->expires_at ?? null),
                    'created_at' => $this->formatTimestamp($row->created_at ?? null),
                ];
            }
        }

        return [
            'change_history_count' => $changeHistoryCount,
            'recent_change_history' => $recentChangeHistory,
            'frozen_snapshots' => $frozenSnapshots,
            'pii_reveal_audits' => $piiRevealAudits,
        ];
    }

    /**
     * @return array{
     *     comments_total: int,
     *     comments_unresolved: int,
     *     comment_mentions_count: int,
     * }
     */
    public function collaborationTelemetry(): array
    {
        $collabTableName = CollaborationOrdersTable::TABLE_NAME;
        $commentsTotal = 0;
        $commentsUnresolved = 0;

        if (Schema::hasTable('tabula_comments')) {
            $commentsTotal = (int) DB::table('tabula_comments')
                ->where('table_name', $collabTableName)
                ->whereNull('deleted_at')
                ->count();

            $commentsUnresolved = (int) DB::table('tabula_comments')
                ->where('table_name', $collabTableName)
                ->whereNull('parent_id')
                ->where('is_resolved', false)
                ->whereNull('deleted_at')
                ->count();
        }

        $commentMentionsCount = Schema::hasTable('tabula_comment_mentions')
            ? (int) DB::table('tabula_comment_mentions')
                ->where('table_name', $collabTableName)
                ->count()
            : 0;

        return [
            'comments_total' => $commentsTotal,
            'comments_unresolved' => $commentsUnresolved,
            'comment_mentions_count' => $commentMentionsCount,
        ];
    }

    /**
     * @return array<int|string, mixed>
     */
    private function decodeJsonArray(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function formatTimestamp(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return CarbonImmutable::parse($value, 'UTC')->toIso8601ZuluString();
    }
}
