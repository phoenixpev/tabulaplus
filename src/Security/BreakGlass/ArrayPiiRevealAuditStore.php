<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use Carbon\CarbonImmutable;
use Tabula\Contracts\PiiRevealAuditStore;

/**
 * In-memory PiiRevealAuditStore for deterministic offline unit and feature tests.
 */
final class ArrayPiiRevealAuditStore implements PiiRevealAuditStore
{
    /** @var list<PiiRevealAuditRecord> */
    private array $records = [];

    public function record(PiiRevealAuditRecord $record): void
    {
        $this->records[] = $record;
    }

    public function pruneOlderThan(int $retentionDays): int
    {
        if ($retentionDays < 1) {
            return 0;
        }

        $cutoff = CarbonImmutable::now('UTC')->subDays($retentionDays);
        $kept = [];
        $deleted = 0;

        foreach ($this->records as $record) {
            $createdAt = $record->createdAt !== '' ? CarbonImmutable::parse($record->createdAt, 'UTC') : null;

            if ($createdAt !== null && $createdAt->lt($cutoff)) {
                $deleted++;
            } else {
                $kept[] = $record;
            }
        }

        $this->records = $kept;

        return $deleted;
    }

    /**
     * @return list<PiiRevealAuditRecord>
     */
    public function all(): array
    {
        return $this->records;
    }

    /**
     * @return list<PiiRevealAuditRecord>
     */
    public function granted(): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (PiiRevealAuditRecord $r): bool => $r->outcome === 'granted',
        ));
    }

    /**
     * @return list<PiiRevealAuditRecord>
     */
    public function denied(): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (PiiRevealAuditRecord $r): bool => in_array($r->outcome, ['denied', 'rate_limited', 'step_up_required'], true),
        ));
    }

    /**
     * @return list<PiiRevealAuditRecord>
     */
    public function copied(): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (PiiRevealAuditRecord $r): bool => $r->outcome === 'copied',
        ));
    }

    public function count(): int
    {
        return count($this->records);
    }

    public function clear(): void
    {
        $this->records = [];
    }
}
