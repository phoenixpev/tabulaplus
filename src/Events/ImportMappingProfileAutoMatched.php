<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when header fingerprinting or default resolution selects an import mapping profile.
 */
final class ImportMappingProfileAutoMatched
{
    use Dispatchable;

    /**
     * @param  'explicit'|'header_fingerprint'|'default'  $reason
     */
    public function __construct(
        public readonly string $tableName,
        public readonly string $profileId,
        public readonly float $score,
        public readonly string $reason,
        public readonly bool $autoApplied,
        public readonly ?string $tenantScope = null,
        public readonly mixed $user = null,
    ) {}
}
