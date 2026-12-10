<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when an import mapping profile is deleted.
 */
final class ImportMappingProfileDeleted
{
    use Dispatchable;

    public function __construct(
        public readonly string $tableName,
        public readonly string $profileId,
        public readonly ?string $tenantScope = null,
        public readonly mixed $user = null,
    ) {}
}
