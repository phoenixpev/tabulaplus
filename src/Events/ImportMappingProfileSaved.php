<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when an import mapping profile is created or updated.
 */
final class ImportMappingProfileSaved
{
    use Dispatchable;

    /**
     * @param  'created'|'updated'  $action
     */
    public function __construct(
        public readonly string $tableName,
        public readonly string $profileId,
        public readonly string $action,
        public readonly string $visibility,
        public readonly ?string $tenantScope = null,
        public readonly mixed $user = null,
    ) {}
}
