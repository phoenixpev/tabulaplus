<?php

declare(strict_types=1);

namespace Tabula\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Dispatched after an external HTTP API or warehouse DataSource request finishes (or hits cache).
 *
 * URLs are sanitized before dispatch; credentials and secret headers are never included.
 */
final readonly class HttpApiDataSourceRequested
{
    use Dispatchable;

    public function __construct(
        public string $tableName,
        public string $method,
        public string $url,
        public string $operation,
        public ?int $statusCode,
        public float $durationMs,
        public bool $cacheHit = false,
        public int $responseBytes = 0,
        public int $redirectCount = 0,
        public ?string $errorReason = null,
    ) {}
}
