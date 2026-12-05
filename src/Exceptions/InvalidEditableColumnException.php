<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use LogicException;
use Throwable;

/**
 * Thrown when a built-in editable CellComponent omits saveUsing() on a non-writable column source.
 */
final class InvalidEditableColumnException extends LogicException
{
    public function __construct(
        string $message,
        public readonly string $columnKey,
        public readonly string $columnClass,
        public readonly string $reason,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function forColumn(string $columnKey, string $columnClass, string $reason): self
    {
        $detail = match ($reason) {
            'dot_relation' => 'targets a dot-relation path without explicit jsonPath() or saveUsing()',
            'value_closure' => 'uses a custom value() closure without saveUsing()',
            'aggregate_or_computed' => sprintf('is a [%s] column without saveUsing()', class_basename($columnClass)),
            default => 'is not directly writable without saveUsing()',
        };

        return new self(
            message: sprintf(
                'Editable column [%s] %s. Provide an explicit ->saveUsing(...) callback or bind a plain attribute / ->jsonPath(...).',
                $columnKey,
                $detail,
            ),
            columnKey: $columnKey,
            columnClass: $columnClass,
            reason: $reason,
        );
    }
}
