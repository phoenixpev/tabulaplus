<?php

declare(strict_types=1);

namespace Tabula\History\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use RuntimeException;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\History\DTO\ChangeHistoryActor;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\DTO\ChangeHistoryPage;
use Tabula\History\DTO\FieldChange;

/**
 * Zero-hard-dependency adapter reading (and optionally recording) spatie/laravel-activitylog activity rows.
 */
final class SpatieActivityLogHistoryDriver implements ChangeHistoryDriver
{
    /** @var class-string<Model> */
    private readonly string $modelClass;

    public function __construct(
        private readonly ?string $logName = null,
        ?string $modelClass = null,
        private readonly bool $recordTabulaWrites = false,
    ) {
        $resolved = ($modelClass !== null && $modelClass !== '')
            ? $modelClass
            : 'Spatie\\Activitylog\\Models\\Activity';

        if (! class_exists($resolved) || ! is_subclass_of($resolved, Model::class)) {
            throw new RuntimeException(sprintf(
                'The Spatie change history driver requires [spatie/laravel-activitylog] (missing model class [%s]). Run: composer require spatie/laravel-activitylog',
                $resolved,
            ));
        }

        $this->modelClass = $resolved;
    }

    public function record(ChangeHistoryEntry $entry): void
    {
        if (! $this->recordTabulaWrites) {
            return;
        }

        $old = [];
        $attributes = [];

        foreach ($entry->changes as $change) {
            $old[$change->field] = $change->redacted ? null : $change->oldValue;
            $attributes[$change->field] = $change->redacted ? null : $change->newValue;
        }

        $tabulaMeta = array_filter([
            'table_name' => $entry->tableName,
            'tenant_scope' => $entry->tenantScope,
            'actor_label' => $entry->actor->label,
            'reason' => $entry->reason,
            'ticket_id' => $entry->ticketId,
            'approval_request_id' => $entry->approvalRequestId,
            'approval_chain_key' => $entry->approvalChainKey,
            'batch_id' => $entry->batchId,
            'reverted_from_entry_id' => $entry->revertedFromEntryId,
            'ip_address' => $entry->ipAddress,
            'user_agent' => $entry->userAgent,
        ], static fn (mixed $val): bool => $val !== null && $val !== '');

        $modelClass = $this->modelClass;
        /** @var Model $activity */
        $activity = new $modelClass;
        $activity->forceFill([
            'log_name' => $this->logName ?? 'default',
            'description' => $entry->reason ?? $entry->event,
            'subject_type' => $entry->subjectType,
            'subject_id' => $entry->subjectId,
            'event' => $entry->event,
            'causer_type' => $entry->actor->type,
            'causer_id' => $entry->actor->id,
            'properties' => [
                'old' => $old,
                'attributes' => $attributes,
                'tabula' => $tabulaMeta,
            ],
            'created_at' => $entry->occurredAt->utc(),
            'updated_at' => $entry->occurredAt->utc(),
        ])->save();
    }

    public function listForRow(
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        ChangeHistoryFilter $filter,
    ): ChangeHistoryPage {
        $facetModels = $this->baseSubjectQuery($subjectType, $subjectId)
            ->select(['id', 'causer_id', 'causer_type', 'event', 'properties', 'created_at'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        $facetEntries = [];

        foreach ($facetModels as $model) {
            if (! $this->matchesTenantScope($model, $tenantScope)) {
                continue;
            }

            $entry = $this->hydrateModel($model, $subjectType, $subjectId, $tenantScope);

            if (InMemoryHistoryQuery::matchesAllowedFields($entry, $filter->allowedFields)) {
                $facetEntries[] = $entry;
            }
        }

        $facets = InMemoryHistoryQuery::collectFacets($facetEntries);
        $perPage = max(1, min(100, $filter->perPage));
        $cursorPos = ArrayChangeHistoryDriver::decodeCursor($filter->cursor);

        $query = $this->baseSubjectQuery($subjectType, $subjectId);
        InMemoryHistoryQuery::applyEloquentFilters($query, $filter, 'causer_id', $cursorPos);
        $query->orderByDesc('created_at')->orderByDesc('id');

        $hasPhpOnlyFilters = $filter->column !== null
            || $filter->allowedFields !== null
            || ($filter->actorQuery !== null && $filter->actorQuery !== '')
            || $cursorPos !== null;

        $batchSize = $hasPhpOnlyFilters ? max($perPage + 1, 50) : ($perPage + 1);
        $filtered = [];
        $page = 1;

        while (count($filtered) <= $perPage) {
            $models = (clone $query)->forPage($page, $batchSize)->get();

            if ($models->isEmpty()) {
                break;
            }

            foreach ($models as $model) {
                if (! $this->matchesTenantScope($model, $tenantScope)) {
                    continue;
                }

                $entry = $this->hydrateModel($model, $subjectType, $subjectId, $tenantScope);

                if (! InMemoryHistoryQuery::matchesFilter($entry, $filter, $cursorPos)) {
                    continue;
                }

                $filtered[] = $entry;

                if (count($filtered) > $perPage) {
                    break 2;
                }
            }

            if ($models->count() < $batchSize) {
                break;
            }

            $page++;
        }

        return InMemoryHistoryQuery::paginateFiltered(
            $filtered,
            $perPage,
            $facets['availableActors'],
            $facets['availableEvents'],
        );
    }

    public function findEntry(
        string $entryId,
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
    ): ?ChangeHistoryEntry {
        $model = $this->baseSubjectQuery($subjectType, $subjectId)
            ->where('id', $entryId)
            ->first();

        if (! $model instanceof Model || ! $this->matchesTenantScope($model, $tenantScope)) {
            return null;
        }

        return $this->hydrateModel($model, $subjectType, $subjectId, $tenantScope);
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

        $safeLimit = max(1, $limit);
        $batchSize = $safeLimit + 1;
        $query = $this->baseSubjectQuery($subjectType, $subjectId)
            ->where('created_at', '>=', InMemoryHistoryQuery::targetOccurredLowerBound($target))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        $after = [];
        $page = 1;

        while (count($after) <= $safeLimit) {
            $models = (clone $query)->forPage($page, $batchSize)->get();

            if ($models->isEmpty()) {
                break;
            }

            foreach ($models as $model) {
                if (! $this->matchesTenantScope($model, $tenantScope)) {
                    continue;
                }

                $entry = $this->hydrateModel($model, $subjectType, $subjectId, $tenantScope);

                if (! InMemoryHistoryQuery::isStrictlyAfterTarget($entry, $target)) {
                    break 2;
                }

                $after[] = $entry;

                if (count($after) > $safeLimit) {
                    break 2;
                }
            }

            if ($models->count() < $batchSize) {
                break;
            }

            $page++;
        }

        return [
            'entries' => array_slice($after, 0, $safeLimit),
            'truncated' => count($after) > $safeLimit,
        ];
    }

    public function supportsRecording(): bool
    {
        return $this->recordTabulaWrites;
    }

    public function pruneBefore(CarbonImmutable $cutoff, ?string $tableName = null): int
    {
        return 0;
    }

    /**
     * @return Builder<Model>
     */
    private function baseSubjectQuery(string $subjectType, string $subjectId): Builder
    {
        $modelClass = $this->modelClass;
        $query = $modelClass::query()
            ->whereIn('subject_type', InMemoryHistoryQuery::resolveSubjectAliases($subjectType))
            ->where('subject_id', $subjectId);

        if ($this->logName !== null && $this->logName !== '') {
            $query->where('log_name', $this->logName);
        }

        return $query;
    }

    private function matchesTenantScope(Model $model, ?string $tenantScope): bool
    {
        $props = $this->extractProperties($model);
        $entryTenant = $props['tabula']['tenant_scope'] ?? null;

        if ($entryTenant === null) {
            return true;
        }

        return $tenantScope !== null && (string) $entryTenant === $tenantScope;
    }

    private function hydrateModel(Model $model, string $subjectType, string $subjectId, ?string $tenantScope): ChangeHistoryEntry
    {
        $props = $this->extractProperties($model);
        $old = is_array($props['old'] ?? null) ? $props['old'] : [];
        $attributes = is_array($props['attributes'] ?? null) ? $props['attributes'] : [];
        $tabulaMeta = is_array($props['tabula'] ?? null) ? $props['tabula'] : [];

        $fields = array_values(array_unique(array_merge(array_keys($old), array_keys($attributes))));
        $changes = [];

        foreach ($fields as $field) {
            if (! is_string($field) || $field === '') {
                continue;
            }

            $oldVal = $old[$field] ?? null;
            $newVal = $attributes[$field] ?? null;

            $changes[] = new FieldChange(
                field: $field,
                oldValue: $oldVal,
                newValue: $newVal,
            );
        }

        $causerId = $model->getAttribute('causer_id');
        $causerType = $model->getAttribute('causer_type');
        $actorIdStr = $causerId !== null && (string) $causerId !== '' ? (string) $causerId : null;
        $actorLabel = is_string($tabulaMeta['actor_label'] ?? null) && $tabulaMeta['actor_label'] !== ''
            ? $tabulaMeta['actor_label']
            : null;

        if ($actorLabel === null && $model->relationLoaded('causer') && $model->getRelation('causer') !== null) {
            $actor = ChangeHistoryActor::fromModel($model->getRelation('causer'));
        } else {
            $actor = new ChangeHistoryActor(
                type: is_string($causerType) && $causerType !== '' ? $causerType : null,
                id: $actorIdStr,
                label: $actorLabel ?? ($actorIdStr !== null ? "User #{$actorIdStr}" : 'System'),
            );
        }

        $rawCreatedAt = $model->getAttribute('created_at');
        $occurredAt = $rawCreatedAt !== null
            ? CarbonImmutable::parse($rawCreatedAt, 'UTC')->utc()
            : CarbonImmutable::now('UTC');

        $event = is_string($model->getAttribute('event')) && $model->getAttribute('event') !== ''
            ? (string) $model->getAttribute('event')
            : 'external';
        $description = $model->getAttribute('description');
        $reason = is_string($tabulaMeta['reason'] ?? null) && $tabulaMeta['reason'] !== ''
            ? $tabulaMeta['reason']
            : (is_string($description) && $description !== '' && $description !== $event ? $description : null);

        return new ChangeHistoryEntry(
            id: (string) $model->getKey(),
            tableName: is_string($tabulaMeta['table_name'] ?? null) ? $tabulaMeta['table_name'] : '*',
            subjectType: $subjectType,
            subjectId: $subjectId,
            tenantScope: $tenantScope,
            event: $event,
            changes: $changes,
            actor: $actor,
            occurredAt: $occurredAt,
            ipAddress: is_string($tabulaMeta['ip_address'] ?? null) ? $tabulaMeta['ip_address'] : null,
            userAgent: is_string($tabulaMeta['user_agent'] ?? null) ? $tabulaMeta['user_agent'] : null,
            reason: $reason,
            ticketId: is_string($tabulaMeta['ticket_id'] ?? null) ? $tabulaMeta['ticket_id'] : null,
            approvalRequestId: is_string($tabulaMeta['approval_request_id'] ?? null) ? $tabulaMeta['approval_request_id'] : null,
            approvalChainKey: is_string($tabulaMeta['approval_chain_key'] ?? null) ? $tabulaMeta['approval_chain_key'] : null,
            batchId: is_string($tabulaMeta['batch_id'] ?? null)
                ? $tabulaMeta['batch_id']
                : (is_string($model->getAttribute('batch_uuid')) ? $model->getAttribute('batch_uuid') : null),
            revertedFromEntryId: is_string($tabulaMeta['reverted_from_entry_id'] ?? null) ? $tabulaMeta['reverted_from_entry_id'] : null,
            meta: $tabulaMeta,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function extractProperties(Model $model): array
    {
        $raw = $model->getAttribute('properties');

        if ($raw instanceof Collection) {
            return $raw->toArray();
        }

        if (is_array($raw)) {
            return $raw;
        }

        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
