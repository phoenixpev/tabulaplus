<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when an automated ingestion download exceeds the configured maximum byte cap.
 */
final class IngestionFileTooLargeException extends RuntimeException
{
    public function __construct(
        public readonly int $actualBytes,
        public readonly int $maxBytes,
        public readonly string $filename,
        ?string $message = null,
        int $code = 422,
        ?Throwable $previous = null,
    ) {
        $resolvedMessage = $message ?? sprintf(
            'Ingestion file [%s] exceeds maximum allowed size (%d bytes > %d bytes).',
            $filename,
            $actualBytes,
            $maxBytes,
        );

        parent::__construct($resolvedMessage, $code, $previous);
    }
}
