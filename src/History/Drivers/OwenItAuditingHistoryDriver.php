<?php

declare(strict_types=1);

namespace Tabula\History\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\History\DTO\ChangeHistoryActor;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\DTO\ChangeHistoryPage;
use Tabula\History\DTO\FieldChange;

/**
 * Zero-hard-dependency read adapter for owen-it/laravel-auditing Audit records.
 */
final class OwenItAuditingHistoryDriver implements ChangeHistoryDriver
{
    /** @var class-string<Model> */
    private readonly string $modelClass;

    public function __construct(?string $modelClass = null)
    {
        $resolved = ($modelClass !== null && $modelClass !== '')
            ? $modelClass
            : 'OwenIt\\Auditing\\Models\\Audit';

        if (! class_exists($resolved) || ! is_subclass_of($resolved, Model::class)) {
            throw new RuntimeException(sprintf(
                'The OwenIt Auditing change history driver requires [owen-it/laravel-auditing] (missing model class [%s]). Run: composer require owen-it/laravel-auditing',
                $resolved,
            ));
        }

        $this->modelClass = $resolved;
    }

    public function record(ChangeHistoryEntry $entry): void
    {
        // Read-only external audit adapter; owen-it records Eloquent lifecycle events natively.
    }

    public function listForRow(
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        ChangeHistoryFilter $filter,
    ): ChangeHistoryPage {
        $facetColumns = ['id', 'user_id', 'user_type', 'event', 'created_at'];

        if ($filter->allowedFields !== null) {
            $facetColumns[] = 'old_values';
            $facetColumns[] = 'new_values';
        }

        $facetModels = $this->baseSubjectQuery($subjectType, $subjectId)
            ->select($facetColumns)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        $facetEntries = [];

        foreach ($facetModels as $model) {
            $entry = $this->hydrateModel($model, $subjectType, $subjectId, $tenantScope);

            if (InMemoryHistoryQuery::matchesAllowedFields($entry, $filter->allowedFields)) {
                $facetEntries[] = $entry;
            }
        }

        $facets = InMemoryHistoryQuery::collectFacets($facetEntries);
        $perPage = max(1, min(100, $filter->perPage));
        $cursorPos = ArrayChangeHistoryDriver::decodeCursor($filter->cursor);

        $query = $this->baseSubjectQuery($subjectType, $subjectId);
        InMemoryHistoryQuery::applyEloquentFilters($query, $filter, 'user_id', $cursorPos);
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

        return $model instanceof Model
            ? $this->hydrateModel($model, $subjectType, $subjectId, $tenantScope)
            : null;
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
        $models = $this->baseSubjectQuery($subjectType, $subjectId)
            ->where('created_at', '>=', InMemoryHistoryQuery::targetOccurredLowerBound($target))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($safeLimit + 1)
            ->get();

        $after = [];

        foreach ($models as $model) {
            $entry = $this->hydrateModel($model, $subjectType, $subjectId, $tenantScope);

            if (! InMemoryHistoryQuery::isStrictlyAfterTarget($entry, $target)) {
                break;
            }

            $after[] = $entry;
        }

        return [
            'entries' => array_slice($after, 0, $safeLimit),
            'truncated' => count($after) > $safeLimit,
        ];
    }

    public function supportsRecording(): bool
    {
        return false;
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

        return $modelClass::query()
            ->whereIn('auditable_type', InMemoryHistoryQuery::resolveSubjectAliases($subjectType))
            ->where('auditable_id', $subjectId);
    }

    private function hydrateModel(Model $model, string $subjectType, string $subjectId, ?string $tenantScope): ChangeHistoryEntry
    {
        $oldValues = $this->decodeJsonMap($model->getAttribute('old_values'));
        $newValues = $this->decodeJsonMap($model->getAttribute('new_values'));
        $fields = array_values(array_unique(array_merge(array_keys($oldValues), array_keys($newValues))));
        $changes = [];

        foreach ($fields as $field) {
            if (! is_string($field) || $field === '') {
                continue;
            }

            $changes[] = new FieldChange(
                field: $field,
                oldValue: $oldValues[$field] ?? null,
                newValue: $newValues[$field] ?? null,
            );
        }

        $userId = $model->getAttribute('user_id');
        $userType = $model->getAttribute('user_type');
        $actorIdStr = $userId !== null && (string) $userId !== '' ? (string) $userId : null;

        if ($model->relationLoaded('user') && $model->getRelation('user') !== null) {
            $actor = ChangeHistoryActor::fromModel($model->getRelation('user'));
        } else {
            $actor = new ChangeHistoryActor(
                type: is_string($userType) && $userType !== '' ? $userType : null,
                id: $actorIdStr,
                label: $actorIdStr !== null ? "User #{$actorIdStr}" : 'System',
            );
        }

        $tagMeta = $this->parseTags($model->getAttribute('tags'));
        $rawCreatedAt = $model->getAttribute('created_at');
        $occurredAt = $rawCreatedAt !== null
            ? CarbonImmutable::parse($rawCreatedAt, 'UTC')->utc()
            : CarbonImmutable::now('UTC');

        $event = is_string($model->getAttribute('event')) && $model->getAttribute('event') !== ''
            ? (string) $model->getAttribute('event')
            : 'external';

        return new ChangeHistoryEntry(
            id: (string) $model->getKey(),
            tableName: '*',
            subjectType: $subjectType,
            subjectId: $subjectId,
            tenantScope: $tenantScope,
            event: $event,
            changes: $changes,
            actor: $actor,
            occurredAt: $occurredAt,
            ipAddress: is_string($model->getAttribute('ip_address')) ? $model->getAttribute('ip_address') : null,
            userAgent: is_string($model->getAttribute('user_agent')) ? $model->getAttribute('user_agent') : null,
            reason: $tagMeta['reason'] ?? null,
            ticketId: $tagMeta['ticket'] ?? null,
            approvalRequestId: $tagMeta['approval'] ?? null,
            approvalChainKey: $tagMeta['chain'] ?? null,
            batchId: $tagMeta['batch'] ?? null,
            revertedFromEntryId: $tagMeta['reverted_from'] ?? null,
            meta: $tagMeta,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonMap(mixed $value): array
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

    /**
     * @return array<string, string>
     */
    private function parseTags(mixed $rawTags): array
    {
        $items = [];

        if (is_array($rawTags)) {
            $items = $rawTags;
        } elseif (is_string($rawTags) && trim($rawTags) !== '') {
            $items = array_map('trim', explode(',', $rawTags));
        }

        $parsed = [];

        foreach ($items as $tag) {
            if (! is_string($tag) || ! str_contains($tag, ':')) {
                continue;
            }

            [$key, $val] = explode(':', $tag, 2);
            $key = strtolower(trim($key));
            $val = trim($val);

            if ($key !== '' && $val !== '') {
                $parsed[$key] = $val;
            }
        }

        return $parsed;
    }
}
