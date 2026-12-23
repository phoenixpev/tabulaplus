<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched when an HttpApiDataSource serves a cached stale payload after an upstream failure.
 */
final readonly class HttpApiDataSourceFallbackUsed
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $method,
        public string $url,
        public string $reason,
        public ?int $statusCode = null,
        public ?int $staleAgeSeconds = null,
    ) {}
}
