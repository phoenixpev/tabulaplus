<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when an AbstractTable class is mounted under multiple route prefixes without explicit disambiguation.
 */
final class AmbiguousTableRouteException extends RuntimeException
{
    /**
     * @param  list<string>  $routePrefixes
     */
    public function __construct(
        string $message,
        public readonly string $tableClass,
        public readonly array $routePrefixes,
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Create a descriptive exception listing every registered route prefix for the given table class.
     *
     * @param  list<string>  $routePrefixes
     */
    public static function forTable(string $tableClass, array $routePrefixes): self
    {
        $prefixes = implode(', ', $routePrefixes);

        return new self(
            message: sprintf(
                'Table [%s] is registered under multiple route prefixes (%s). Call ->forRoutePrefix(...) to disambiguate.',
                $tableClass,
                $prefixes,
            ),
            tableClass: $tableClass,
            routePrefixes: $routePrefixes,
        );
    }
}
