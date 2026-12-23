<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Tabula\AbstractTable;

/**
 * Dispatched when a partner requests a 6-digit OTP verification code (never includes the code or raw token).
 */
final readonly class TablePortalOtpRequested
{
    use Dispatchable;

    /**
     * @param  class-string<AbstractTable>  $tableClass
     */
    public function __construct(
        public string $tableClass,
        public string $tableName,
        public string $grantId,
        public string $maskedEmail,
        public ?string $ip,
    ) {}
}
