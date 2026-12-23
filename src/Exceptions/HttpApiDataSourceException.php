<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when an external HTTP API or analytical warehouse DataSource request fails safely.
 */
final class HttpApiDataSourceException extends RuntimeException
{
    public const REASON_REQUEST_FAILED = 'request_failed';

    public const REASON_HTTP_ERROR = 'http_error';

    public const REASON_GRAPHQL_ERROR = 'graphql_error';

    public const REASON_RESPONSE_TOO_LARGE = 'response_too_large';

    public const REASON_INVALID_JSON = 'invalid_json';

    public const REASON_INVALID_RESPONSE = 'invalid_response';

    public const REASON_UNSAFE_PATH = 'unsafe_path';

    public function __construct(
        string $message,
        public readonly string $reason = self::REASON_HTTP_ERROR,
        public readonly ?int $statusCode = null,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * @return array{message: string, reason: string, status_code: int|null}
     */
    public function __debugInfo(): array
    {
        return [
            'message' => $this->getMessage(),
            'reason' => $this->reason,
            'status_code' => $this->statusCode,
        ];
    }
}
