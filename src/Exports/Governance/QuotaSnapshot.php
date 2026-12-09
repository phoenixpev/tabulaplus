<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

/**
 * Immutable read-only quota usage snapshot for export modal display.
 */
final readonly class QuotaSnapshot
{
    /**
     * @param  list<array{
     *     scope: 'actor'|'tenant',
     *     metric: 'rows'|'jobs',
     *     window_seconds: int,
     *     limit: int,
     *     used: int,
     *     remaining: int,
     *     reset_at: string,
     * }>  $buckets
     */
    public function __construct(
        public array $buckets = [],
    ) {}

    /**
     * @return list<array{
     *     scope: 'actor'|'tenant',
     *     metric: 'rows'|'jobs',
     *     window_seconds: int,
     *     limit: int,
     *     used: int,
     *     remaining: int,
     *     reset_at: string,
     * }>
     */
    public function toArray(): array
    {
        return $this->buckets;
    }
}
