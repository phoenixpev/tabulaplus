<?php

declare(strict_types=1);

namespace Tabula\Security\BreakGlass;

use Illuminate\Support\Facades\Log;
use Tabula\Contracts\PiiRevealAuditStore;

/**
 * Structured zero-plaintext Laravel log driver for break-glass PII reveal and copy audits.
 */
final class LogPiiRevealAuditStore implements PiiRevealAuditStore
{
    public function __construct(
        private readonly ?string $channel = null,
    ) {}

    public function record(PiiRevealAuditRecord $record): void
    {
        $logger = $this->channel !== null && $this->channel !== ''
            ? Log::channel($this->channel)
            : Log::getFacadeRoot();

        $level = in_array($record->outcome, ['denied', 'rate_limited', 'step_up_required'], true)
            ? 'warning'
            : 'info';

        $logger->{$level}('Tabula break-glass PII reveal audit', $record->toArray());
    }

    public function pruneOlderThan(int $retentionDays): int
    {
        return 0;
    }
}
