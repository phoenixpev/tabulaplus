<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use SensitiveParameter;
use Tabula\Portals\DTO\PartnerPortalGrantRecord;

/**
 * Contract for delivering short-lived 6-digit partner portal OTP verification codes.
 */
interface PartnerPortalOtpSender
{
    public function send(
        PartnerPortalGrantRecord $grant,
        #[SensitiveParameter]
        string $code,
        int $ttlSeconds,
    ): void;
}
