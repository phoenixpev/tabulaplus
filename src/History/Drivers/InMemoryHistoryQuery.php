<?php

declare(strict_types=1);

namespace Tabula\History\Drivers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\DTO\ChangeHistoryPage;

/**
 * Shared filtering, facet extraction, numeric/ULID ID comparison, and keyset pagination helpers for history drivers.
 *
 * @internal
 */
final class InMemoryHistoryQuery
{
    private function __construct() {}

    /**
     * Resolve all morph aliases and FQCN candidates for an Eloquent subject type.
     *
     * @return list<string>
     */
    public static function resolveSubjectAliases(string $subjectType): array
    {
        $aliases = [$subjectType];
        $morphed = Relation::getMorphedModel($subjectType);

        if (is_string($morphed) && $morphed !== '' && ! in_array($morphed, $aliases, true)) {
            $aliases[] = $morphed;
        }

        $reverse = array_search($subjectType, Relation::morphMap(), true);

        if (is_string($reverse) && $reverse !== '' && ! in_array($reverse, $aliases, true)) {
            $aliases[] = $reverse;
        }

        return $aliases;
    }

    /**
     * Compare two entry identifiers numerically when both are unsigned integers (e.g. auto-increment PKs),
     * falling back to lexicographical comparison for ULIDs/UUIDs.
     */
    public static function compareIds(string $a, string $b): int
    {
        if (ctype_digit($a) && ctype_digit($b)) {
            $na = ltrim($a, '0');
            $nb = ltrim($b, '0');
            $na = $na === '' ? '0' : $na;
            $nb = $nb === '' ? '0' : $nb;
            $lenCmp = strlen($na) <=> strlen($nb);

            return $lenCmp !== 0 ? $lenCmp : strcmp($na, $nb);
        }

        return strcmp($a, $b);
    }

    public static function compareEntriesDesc(ChangeHistoryEntry $a, ChangeHistoryEntry $b): int
    {
        $cmpTime = strcmp(
            $b->occurredAt->utc()->format('Y-m-d H:i:s.u'),
            $a->occurredAt->utc()->format('Y-m-d H:i:s.u'),
        );

        if ($cmpTime !== 0) {
            return $cmpTime;
        }

        return self::compareIds($b->id, $a->id);
    }

    public static function isStrictlyBeforeCursor(ChangeHistoryEntry $entry, string $cursorOccurred, string $cursorId): bool
    {
        $entryOccurred = $entry->occurredAt->utc()->format('Y-m-d H:i:s.u');
        $cmpTime = strcmp($entryOccurred, $cursorOccurred);

        if ($cmpTime < 0) {
            return true;
        }

        return $cmpTime === 0 && self::compareIds($entry->id, $cursorId) < 0;
    }

    public static function isStrictlyAfterTarget(ChangeHistoryEntry $entry, ChangeHistoryEntry $target): bool
    {
        $entryOccurred = $entry->occurredAt->utc()->format('Y-m-d H:i:s.u');
        $targetOccurred = $target->occurredAt->utc()->format('Y-m-d H:i:s.u');
        $cmpTime = strcmp($entryOccurred, $targetOccurred);

        return $cmpTime > 0 || ($cmpTime === 0 && self::compareIds($entry->id, $target->id) > 0);
    }

    /**
     * Determine whether an entry exposes at least one allowed field or is a metadata lifecycle event.
     *
     * @param  list<string>|null  $allowedFields
     */
    public static function matchesAllowedFields(ChangeHistoryEntry $entry, ?array $allowedFields): bool
    {
        if ($allowedFields === null) {
            return true;
        }

        foreach ($entry->changedFieldKeys() as $field) {
            if (in_array($field, $allowedFields, true)) {
                return true;
            }
        }

        return in_array($entry->event, ['created', 'approval'], true);
    }

    /**
     * @param  array{o: string, i: string}|null  $cursorPos
     */
    public static function matchesFilter(ChangeHistoryEntry $entry, ChangeHistoryFilter $filter, ?array $cursorPos = null): bool
    {
        if ($filter->column !== null && ! in_array($filter->column, $entry->changedFieldKeys(), true)) {
            return false;
        }

        if (! self::matchesAllowedFields($entry, $filter->allowedFields)) {
            return false;
        }

        if ($filter->actorId !== null && $entry->actor->id !== $filter->actorId) {
            return false;
        }

        if ($filter->actorQuery !== null && $filter->actorQuery !== '' && mb_stripos($entry->actor->label, $filter->actorQuery) === false) {
            return false;
        }

        if ($filter->event !== null && $entry->event !== $filter->event) {
            return false;
        }

        if ($filter->from !== null && $entry->occurredAt->lt($filter->from)) {
            return false;
        }

        if ($filter->to !== null && $entry->occurredAt->gt($filter->to)) {
            return false;
        }

        if ($cursorPos !== null && ! self::isStrictlyBeforeCursor($entry, $cursorPos['o'], $cursorPos['i'])) {
            return false;
        }

        return true;
    }

    /**
     * @param  iterable<ChangeHistoryEntry>  $entries
     * @return array{availableActors: list<array{id: string, label: string}>, availableEvents: list<string>}
     */
    public static function collectFacets(iterable $entries): array
    {
        $availableActors = [];
        $seenActors = [];
        $availableEvents = [];

        foreach ($entries as $entry) {
            if (! in_array($entry->event, $availableEvents, true)) {
                $availableEvents[] = $entry->event;
            }

            if ($entry->actor->id !== null && ! isset($seenActors[$entry->actor->id])) {
                $seenActors[$entry->actor->id] = true;
                $availableActors[] = [
                    'id' => $entry->actor->id,
                    'label' => $entry->actor->label,
                ];
            }
        }

        return [
            'availableActors' => $availableActors,
            'availableEvents' => $availableEvents,
        ];
    }

    /**
     * @param  list<ChangeHistoryEntry>  $filteredEntries
     * @param  list<array{id: string, label: string}>  $availableActors
     * @param  list<string>  $availableEvents
     */
    public static function paginateFiltered(
        array $filteredEntries,
        int $perPage,
        array $availableActors,
        array $availableEvents,
    ): ChangeHistoryPage {
        $boundedPerPage = max(1, min(100, $perPage));
        $hasMore = count($filteredEntries) > $boundedPerPage;
        $pageEntries = array_slice($filteredEntries, 0, $boundedPerPage);
        $last = $pageEntries !== [] ? $pageEntries[count($pageEntries) - 1] : null;

        return new ChangeHistoryPage(
            entries: $pageEntries,
            nextCursor: ($hasMore && $last !== null) ? ArrayChangeHistoryDriver::encodeCursor($last) : null,
            hasMore: $hasMore,
            availableActors: $availableActors,
            availableEvents: $availableEvents,
        );
    }

    /**
     * Push SQL-compatible filters and coarse cursor bounds down to external Eloquent audit queries.
     *
     * @param  Builder<Model>  $query
     * @param  array{o: string, i: string}|null  $cursorPos
     */
    public static function applyEloquentFilters(
        Builder $query,
        ChangeHistoryFilter $filter,
        string $actorColumn,
        ?array $cursorPos = null,
    ): void {
        if ($filter->actorId !== null && $filter->actorId !== '') {
            $query->where($actorColumn, $filter->actorId);
        }

        if ($filter->event !== null && $filter->event !== '') {
            $query->where('event', $filter->event);
        }

        if ($filter->from !== null) {
            $query->where('created_at', '>=', $filter->from->utc()->format('Y-m-d H:i:s'));
        }

        if ($filter->to !== null) {
            $query->where('created_at', '<', $filter->to->utc()->addSecond()->format('Y-m-d H:i:s'));
        }

        if ($cursorPos !== null && preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})/', $cursorPos['o'], $matches) === 1) {
            $cursorSecond = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $matches[1], 'UTC');

            if ($cursorSecond !== false) {
                $query->where('created_at', '<', $cursorSecond->addSecond()->format('Y-m-d H:i:s'));
            }
        }
    }

    public static function targetOccurredLowerBound(ChangeHistoryEntry $target): string
    {
        return $target->occurredAt->utc()->format('Y-m-d H:i:s');
    }
}
