<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use InvalidArgumentException;
use Throwable;

/**
 * Thrown when an import column transform configuration or cell execution fails validation.
 */
final class InvalidImportTransformException extends InvalidArgumentException
{
    public function __construct(
        string $message,
        public readonly ?string $columnKey = null,
        public readonly ?string $transformType = null,
        int $code = 422,
        ?Throwable $previous = null,
        public readonly bool $abortedRule = false,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function unknownType(string $type, ?string $columnKey = null): self
    {
        return new self(
            message: sprintf('Unsupported import transform type [%s].', $type),
            columnKey: $columnKey,
            transformType: $type,
        );
    }

    public static function invalidParameter(string $message, ?string $columnKey = null, ?string $transformType = null): self
    {
        return new self(
            message: $message,
            columnKey: $columnKey,
            transformType: $transformType,
        );
    }

    public static function executionFailed(
        string $message,
        ?string $columnKey = null,
        ?string $transformType = null,
        bool $abortedRule = false,
    ): self {
        return new self(
            message: $message,
            columnKey: $columnKey,
            transformType: $transformType,
            abortedRule: $abortedRule,
        );
    }
}
