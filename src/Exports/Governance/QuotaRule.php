<?php

declare(strict_types=1);

namespace Tabula\Exports\Governance;

use InvalidArgumentException;
use Tabula\Enums\QuotaScope;

/**
 * Immutable single export volume quota rule (actor or tenant scope, rows or jobs metric, sliding window).
 */
final readonly class QuotaRule
{
    public int $limit;

    public int $windowSeconds;

    public function __construct(
        public QuotaScope $scope,
        public string $metric,
        int $limit,
        int $windowSeconds,
    ) {
        if (! in_array($metric, ['rows', 'jobs'], true)) {
            throw new InvalidArgumentException("Unsupported quota metric [{$metric}]; expected 'rows' or 'jobs'.");
        }

        $this->limit = max(0, $limit);
        $this->windowSeconds = max(1, $windowSeconds);
    }

    public function incrementFor(int $rowCount): int
    {
        return $this->metric === 'jobs' ? 1 : max(0, $rowCount);
    }
}
