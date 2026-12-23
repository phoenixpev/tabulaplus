<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a partner verifies an OTP code and establishes a portal session (never includes raw tokens).
 */
final readonly class TablePortalOtpVerified
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public string $tableClass,
        public string $tableName,
        public string $grantId,
        public string $sessionId,
        public ?string $ip,
        public ?string $userAgentHash,
    ) {}
}
