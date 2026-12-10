<?php

declare(strict_types=1);

namespace Tabula\History\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\History\DTO\ChangeHistoryActor;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\DTO\ChangeHistoryPage;
use Tabula\History\DTO\FieldChange;

/**
 * Relational database driver persisting audit logs in tabula_change_history with ULID keyset pagination and tenant isolation.
 */
final class DatabaseChangeHistoryDriver implements ChangeHistoryDriver
{
    public function __construct(
        private readonly ?string $connection = null,
        private readonly string $table = 'tabula_change_history',
    ) {}

    public function record(ChangeHistoryEntry $entry): void
    {
        $id = $entry->id !== '' ? $entry->id : (string) Str::ulid();
        $changes = array_map(
            static fn (FieldChange $change): array => $change->toStorageArray(),
            $entry->changes,
        );
        $changedFields = $entry->changedFieldKeys();

        $this->db()->table($this->table)->insert([
            'id' => $id,
            'table_name' => $entry->tableName,
            'subject_type' => $entry->subjectType,
            'subject_id' => $entry->subjectId,
            'tenant_scope' => $entry->tenantScope,
            'event' => $entry->event,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
            'changed_fields' => json_encode($changedFields, JSON_THROW_ON_ERROR),
            'actor_type' => $entry->actor->type,
            'actor_id' => $entry->actor->id,
            'actor_label' => $entry->actor->label,
            'ip_address' => $entry->ipAddress,
            'user_agent' => $entry->userAgent !== null ? mb_substr($entry->userAgent, 0, 512) : null,
            'reason' => $entry->reason,
            'ticket_id' => $entry->ticketId,
            'approval_request_id' => $entry->approvalRequestId,
            'approval_chain_key' => $entry->approvalChainKey,
            'batch_id' => $entry->batchId,
            'reverted_from_entry_id' => $entry->revertedFromEntryId,
            'meta' => $entry->meta !== [] ? json_encode($entry->meta, JSON_THROW_ON_ERROR) : null,
            'occurred_at' => $entry->occurredAt->utc()->format('Y-m-d H:i:s.u'),
            'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function listForRow(
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        ChangeHistoryFilter $filter,
    ): ChangeHistoryPage {
        $baseQuery = $this->baseSubjectQuery($subjectType, $subjectId, $tenantScope);

        $facetQuery = (clone $baseQuery)
            ->select(['actor_id', 'actor_label', 'event']);
        $this->applyAllowedFieldsFilter($facetQuery, $filter->allowedFields);

        $facetRows = $facetQuery
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        $availableActors = [];
        $seenActors = [];
        $availableEvents = [];

        foreach ($facetRows as $row) {
            $event = is_string($row->event ?? null) ? $row->event : '';

            if ($event !== '' && ! in_array($event, $availableEvents, true)) {
                $availableEvents[] = $event;
            }

            $actorId = isset($row->actor_id) && (string) $row->actor_id !== '' ? (string) $row->actor_id : null;

            if ($actorId !== null && ! isset($seenActors[$actorId])) {
                $seenActors[$actorId] = true;
                $availableActors[] = [
                    'id' => $actorId,
                    'label' => is_string($row->actor_label ?? null) && $row->actor_label !== ''
                        ? $row->actor_label
                        : "User #{$actorId}",
                ];
            }
        }

        $query = clone $baseQuery;

        if ($filter->column !== null && $filter->column !== '') {
            $query->whereJsonContains('changed_fields', $filter->column);
        }

        $this->applyAllowedFieldsFilter($query, $filter->allowedFields);

        if ($filter->actorId !== null && $filter->actorId !== '') {
            $query->where('actor_id', $filter->actorId);
        }

        if ($filter->actorQuery !== null && $filter->actorQuery !== '') {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filter->actorQuery).'%';
            $query->where('actor_label', 'like', $term);
        }

        if ($filter->event !== null && $filter->event !== '') {
            $query->where('event', $filter->event);
        }

        if ($filter->from !== null) {
            $query->where('occurred_at', '>=', $filter->from->utc()->format('Y-m-d H:i:s.u'));
        }

        if ($filter->to !== null) {
            $query->where('occurred_at', '<=', $filter->to->utc()->format('Y-m-d H:i:s.u'));
        }

        $cursorPos = ArrayChangeHistoryDriver::decodeCursor($filter->cursor);

        if ($cursorPos !== null) {
            $cursorOccurred = $cursorPos['o'];
            $cursorId = $cursorPos['i'];

            $query->where('occurred_at', '<=', $cursorOccurred)
                ->where(static function (Builder $sub) use ($cursorOccurred, $cursorId): void {
                    $sub->where('occurred_at', '<', $cursorOccurred)
                        ->orWhere(static function (Builder $tie) use ($cursorOccurred, $cursorId): void {
                            $tie->where('occurred_at', '=', $cursorOccurred)
                                ->where('id', '<', $cursorId);
                        });
                });
        }

        $perPage = max(1, min(100, $filter->perPage));
        $rows = $query
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($perPage + 1)
            ->get();

        $entries = [];

        foreach ($rows as $row) {
            $entries[] = $this->hydrateRow($row);
        }

        $hasMore = count($entries) > $perPage;
        $pageEntries = array_slice($entries, 0, $perPage);
        $last = $pageEntries !== [] ? $pageEntries[count($pageEntries) - 1] : null;
        $nextCursor = ($hasMore && $last !== null) ? ArrayChangeHistoryDriver::encodeCursor($last) : null;

        return new ChangeHistoryPage(
            entries: $pageEntries,
            nextCursor: $nextCursor,
            hasMore: $hasMore,
            availableActors: $availableActors,
            availableEvents: $availableEvents,
        );
    }

    public function findEntry(
        string $entryId,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): ?ChangeHistoryEntry {
        $row = $this->baseSubjectQuery($subjectType, $subjectId, $tenantScope)
            ->where('id', $entryId)
            ->first();

        return $row !== null ? $this->hydrateRow($row) : null;
    }

    public function entriesAfter(
        string $entryId,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        int $limit,
    ): array {
        $target = $this->findEntry($entryId, $subjectType, $subjectId, $tenantScope);

        if ($target === null) {
            return ['entries' => [], 'truncated' => false];
        }

        $targetOccurred = $target->occurredAt->utc()->format('Y-m-d H:i:s.u');
        $targetId = $target->id;
        $safeLimit = max(1, $limit);

        $rows = $this->baseSubjectQuery($subjectType, $subjectId, $tenantScope)
            ->where('occurred_at', '>=', $targetOccurred)
            ->where(static function (Builder $sub) use ($targetOccurred, $targetId): void {
                $sub->where('occurred_at', '>', $targetOccurred)
                    ->orWhere(static function (Builder $tie) use ($targetOccurred, $targetId): void {
                        $tie->where('occurred_at', '=', $targetOccurred)
                            ->where('id', '>', $targetId);
                    });
            })
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($safeLimit + 1)
            ->get();

        $entries = [];

        foreach ($rows as $row) {
            $entries[] = $this->hydrateRow($row);
        }

        $truncated = count($entries) > $safeLimit;

        return [
            'entries' => array_slice($entries, 0, $safeLimit),
            'truncated' => $truncated,
        ];
    }

    public function supportsRecording(): bool
    {
        return true;
    }

    public function tableExists(): bool
    {
        return Schema::connection($this->connection)->hasTable($this->table);
    }

    public function pruneBefore(CarbonImmutable $cutoff, ?string $tableName = null): int
    {
        if (! $this->tableExists()) {
            return 0;
        }

        $query = $this->db()->table($this->table)
            ->where('occurred_at', '<', $cutoff->utc()->format('Y-m-d H:i:s.u'));

        if ($tableName !== null && $tableName !== '') {
            $query->where('table_name', $tableName);
        }

        return (int) $query->delete();
    }

    /**
     * @param  list<string>|null  $allowedFields
     */
    private function applyAllowedFieldsFilter(Builder $query, ?array $allowedFields): void
    {
        if ($allowedFields === null) {
            return;
        }

        $query->where(static function (Builder $sub) use ($allowedFields): void {
            foreach ($allowedFields as $field) {
                $sub->orWhereJsonContains('changed_fields', $field);
            }

            $sub->orWhereIn('event', ['created', 'approval']);
        });
    }

    private function baseSubjectQuery(string $subjectType, string $subjectId, ?string $tenantScope): Builder
    {
        $query = $this->db()->table($this->table)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId);

        if ($tenantScope !== null) {
            $query->where('tenant_scope', $tenantScope);
        } else {
            $query->whereNull('tenant_scope');
        }

        return $query;
    }

    private function hydrateRow(object $row): ChangeHistoryEntry
    {
        $rawChanges = $this->decodeJsonArray($row->changes ?? null);
        $changes = [];

        foreach ($rawChanges as $item) {
            if (is_array($item)) {
                $changes[] = FieldChange::fromStorageArray($item);
            }
        }

        $rawChangedFields = $this->decodeJsonArray($row->changed_fields ?? null);
        $changedFields = [];

        foreach ($rawChangedFields as $field) {
            if (is_string($field) && $field !== '') {
                $changedFields[] = $field;
            }
        }

        $rawMeta = $this->decodeJsonArray($row->meta ?? null);

        $actorId = isset($row->actor_id) && (string) $row->actor_id !== '' ? (string) $row->actor_id : null;
        $actorLabel = is_string($row->actor_label ?? null) && $row->actor_label !== ''
            ? $row->actor_label
            : ($actorId !== null ? "User #{$actorId}" : 'System');

        $occurredAt = CarbonImmutable::parse((string) ($row->occurred_at ?? 'now'), 'UTC')->utc();

        return new ChangeHistoryEntry(
            id: (string) $row->id,
            tableName: (string) $row->table_name,
            subjectType: (string) $row->subject_type,
            subjectId: (string) $row->subject_id,
            tenantScope: isset($row->tenant_scope) && is_string($row->tenant_scope) ? $row->tenant_scope : null,
            event: (string) $row->event,
            changes: $changes,
            actor: new ChangeHistoryActor(
                type: isset($row->actor_type) && is_string($row->actor_type) ? $row->actor_type : null,
                id: $actorId,
                label: $actorLabel,
            ),
            occurredAt: $occurredAt,
            ipAddress: isset($row->ip_address) && is_string($row->ip_address) ? $row->ip_address : null,
            userAgent: isset($row->user_agent) && is_string($row->user_agent) ? $row->user_agent : null,
            reason: isset($row->reason) && is_string($row->reason) ? $row->reason : null,
            ticketId: isset($row->ticket_id) && is_string($row->ticket_id) ? $row->ticket_id : null,
            approvalRequestId: isset($row->approval_request_id) && is_string($row->approval_request_id) ? $row->approval_request_id : null,
            approvalChainKey: isset($row->approval_chain_key) && is_string($row->approval_chain_key) ? $row->approval_chain_key : null,
            batchId: isset($row->batch_id) && is_string($row->batch_id) ? $row->batch_id : null,
            revertedFromEntryId: isset($row->reverted_from_entry_id) && is_string($row->reverted_from_entry_id) ? $row->reverted_from_entry_id : null,
            meta: $rawMeta,
            changedFields: $changedFields !== [] ? $changedFields : null,
        );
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

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }
}
