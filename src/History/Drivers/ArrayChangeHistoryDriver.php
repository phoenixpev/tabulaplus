<?php

declare(strict_types=1);

namespace Tabula\History\Drivers;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Assert;
use Tabula\Contracts\ChangeHistoryDriver;
use Tabula\History\DTO\ChangeHistoryEntry;
use Tabula\History\DTO\ChangeHistoryFilter;
use Tabula\History\DTO\ChangeHistoryPage;

/**
 * In-memory change history driver and Tabula::fakeChangeHistory() assertion helper.
 */
final class ArrayChangeHistoryDriver implements ChangeHistoryDriver
{
    /** @var list<ChangeHistoryEntry> */
    private array $entries = [];

    public function record(ChangeHistoryEntry $entry): void
    {
        $this->entries[] = $entry;
    }

    public function listForRow(
        string $subjectType,
        string $subjectId,
        ?string $tenantScope,
        ChangeHistoryFilter $filter,
    ): ChangeHistoryPage {
        $subjectEntries = $this->sortedSubjectEntries($subjectType, $subjectId, $tenantScope);
        $facetEntries = array_filter(
            $subjectEntries,
            static fn (ChangeHistoryEntry $entry): bool => InMemoryHistoryQuery::matchesAllowedFields($entry, $filter->allowedFields),
        );
        $facets = InMemoryHistoryQuery::collectFacets($facetEntries);
        $cursorPos = self::decodeCursor($filter->cursor);
        $filtered = [];

        foreach ($subjectEntries as $entry) {
            if (InMemoryHistoryQuery::matchesFilter($entry, $filter, $cursorPos)) {
                $filtered[] = $entry;
            }
        }

        return InMemoryHistoryQuery::paginateFiltered(
            $filtered,
            $filter->perPage,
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
        foreach ($this->sortedSubjectEntries($subjectType, $subjectId, $tenantScope) as $entry) {
            if ($entry->id === $entryId) {
                return $entry;
            }
        }

        return null;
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
        $after = [];

        foreach ($this->sortedSubjectEntries($subjectType, $subjectId, $tenantScope) as $entry) {
            if (InMemoryHistoryQuery::isStrictlyAfterTarget($entry, $target)) {
                $after[] = $entry;

                if (count($after) > $safeLimit) {
                    break;
                }
            }
        }

        return [
            'entries' => array_slice($after, 0, $safeLimit),
            'truncated' => count($after) > $safeLimit,
        ];
    }

    public function supportsRecording(): bool
    {
        return true;
    }

    public function pruneBefore(CarbonImmutable $cutoff, ?string $tableName = null): int
    {
        $cutoffUtc = $cutoff->utc();
        $retained = [];
        $deleted = 0;

        foreach ($this->entries as $entry) {
            $matchesTable = $tableName === null || $entry->tableName === $tableName;

            if ($matchesTable && $entry->occurredAt->utc()->lt($cutoffUtc)) {
                $deleted++;

                continue;
            }

            $retained[] = $entry;
        }

        $this->entries = $retained;

        return $deleted;
    }

    /**
     * @return list<ChangeHistoryEntry>
     */
    public function all(): array
    {
        return $this->entries;
    }

    public function reset(): self
    {
        $this->entries = [];

        return $this;
    }

    public function assertRecorded(callable|string|null $predicateOrEvent = null, ?int $times = null): self
    {
        $matches = array_values(array_filter(
            $this->entries,
            static function (ChangeHistoryEntry $entry) use ($predicateOrEvent): bool {
                if ($predicateOrEvent === null) {
                    return true;
                }

                if (is_string($predicateOrEvent)) {
                    return $entry->event === $predicateOrEvent || $entry->tableName === $predicateOrEvent;
                }

                return (bool) $predicateOrEvent($entry);
            },
        ));

        if ($times !== null) {
            Assert::assertCount(
                $times,
                $matches,
                sprintf('Expected %d recorded change history entries, got %d.', $times, count($matches)),
            );
        } else {
            Assert::assertNotEmpty($matches, 'Expected at least one matching recorded change history entry.');
        }

        return $this;
    }

    public function assertNothingRecorded(): self
    {
        Assert::assertCount(
            0,
            $this->entries,
            sprintf('Expected 0 change history entries, found %d.', count($this->entries)),
        );

        return $this;
    }

    public function assertFieldRecorded(string $field, mixed $expectedOld = null, mixed $expectedNew = null): self
    {
        $checkOld = func_num_args() >= 2;
        $checkNew = func_num_args() >= 3;

        foreach ($this->entries as $entry) {
            foreach ($entry->changes as $change) {
                if ($change->field !== $field) {
                    continue;
                }

                if ($checkOld && $change->oldValue !== $expectedOld) {
                    continue;
                }

                if ($checkNew && $change->newValue !== $expectedNew) {
                    continue;
                }

                Assert::assertTrue(true);

                return $this;
            }
        }

        Assert::fail(sprintf('Failed asserting that field [%s] was recorded in change history.', $field));
    }

    public function assertFieldRedacted(string $field): self
    {
        foreach ($this->entries as $entry) {
            foreach ($entry->changes as $change) {
                if ($change->field === $field && $change->redacted && $change->oldValue === null && $change->newValue === null) {
                    Assert::assertTrue(true);

                    return $this;
                }
            }
        }

        Assert::fail(sprintf('Failed asserting that sensitive field [%s] was recorded as redacted.', $field));
    }

    public function assertRevertRecorded(?string $field = null, ?string $sourceEntryId = null): self
    {
        foreach ($this->entries as $entry) {
            if (! in_array($entry->event, ['revert_field', 'restore_snapshot'], true)) {
                continue;
            }

            if ($sourceEntryId !== null && $entry->revertedFromEntryId !== $sourceEntryId) {
                continue;
            }

            if ($field !== null && ! in_array($field, $entry->changedFieldKeys(), true)) {
                continue;
            }

            Assert::assertTrue(true);

            return $this;
        }

        Assert::fail('Failed asserting that a revert change history entry was recorded.');
    }

    public static function encodeCursor(ChangeHistoryEntry $entry): string
    {
        $payload = [
            'o' => $entry->occurredAt->utc()->format('Y-m-d H:i:s.u'),
            'i' => $entry->id,
        ];

        return rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * @return array{o: string, i: string}|null
     */
    public static function decodeCursor(?string $cursor): ?array
    {
        if ($cursor === null || trim($cursor) === '') {
            return null;
        }

        $padded = strtr(trim($cursor), '-_', '+/');
        $mod = strlen($padded) % 4;

        if ($mod !== 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }

        $decoded = base64_decode($padded, true);

        if (! is_string($decoded) || $decoded === '') {
            return null;
        }

        $json = json_decode($decoded, true);

        if (! is_array($json) || ! is_string($json['o'] ?? null) || ! is_string($json['i'] ?? null) || trim($json['i']) === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?$/', $json['o'], $matches) !== 1) {
            return null;
        }

        $fraction = str_pad($matches[2] ?? '', 6, '0', STR_PAD_RIGHT);
        $normalized = $matches[1].'.'.$fraction;

        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d H:i:s.u', $normalized, 'UTC');
        } catch (\Throwable) {
            return null;
        }

        if ($parsed === false || $parsed->format('Y-m-d H:i:s.u') !== $normalized) {
            return null;
        }

        return ['o' => $normalized, 'i' => $json['i']];
    }

    /**
     * @return list<ChangeHistoryEntry>
     */
    private function sortedSubjectEntries(string $subjectType, string $subjectId, ?string $tenantScope): array
    {
        $matching = [];

        foreach ($this->entries as $entry) {
            if (
                $entry->subjectType === $subjectType
                && $entry->subjectId === $subjectId
                && $entry->tenantScope === $tenantScope
            ) {
                $matching[] = $entry;
            }
        }

        usort($matching, InMemoryHistoryQuery::compareEntriesDesc(...));

        return $matching;
    }
}
