<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use InvalidArgumentException;
use Throwable;

/**
 * Thrown when a formula violates column visibility, masking, cycle, or security sandbox policies.
 */
final class FormulaSecurityException extends InvalidArgumentException
{
    public function __construct(
        string $message,
        public readonly int $offset = 0,
        public readonly int $length = 0,
        public readonly string $diagnosticCode = 'disallowed_column',
        public readonly ?string $columnKey = null,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function disallowedColumn(
        string $columnKey,
        int $offset = 0,
        int $length = 0,
        string $diagnosticCode = 'disallowed_column',
    ): self {
        return new self(
            message: sprintf('Column [%s] cannot be referenced in formulas.', $columnKey),
            offset: $offset,
            length: $length,
            diagnosticCode: $diagnosticCode,
            columnKey: $columnKey,
        );
    }
}
