<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use InvalidArgumentException;
use Throwable;

/**
 * Thrown when cursor or load-more pagination is paired with sortable columns that use SQL subquery aliases, closures, or dot-relations.
 */
final class UnsupportedCursorSortException extends InvalidArgumentException
{
    /**
     * @param  list<string>  $columns
     */
    public function __construct(
        string $message,
        public readonly string $tableClass,
        public readonly array $columns,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Create a descriptive exception listing the table class and unsupported sortable column keys.
     *
     * @param  list<string>  $columns
     */
    public static function forColumns(string $tableClass, array $columns): self
    {
        return new self(
            message: sprintf(
                'Table [%s] uses cursor pagination with unsupported sortable columns (%s). Subquery aliases, custom closures, and dot-relation attributes are not allowed in cursor mode.',
                $tableClass,
                implode(', ', $columns),
            ),
            tableClass: $tableClass,
            columns: $columns,
        );
    }
}
