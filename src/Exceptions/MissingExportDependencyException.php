<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use RuntimeException;

/**
 * Thrown when an optional export/import format driver dependency such as openspout/openspout is missing.
 */
final class MissingExportDependencyException extends RuntimeException
{
    public static function forXlsx(): self
    {
        return new self(
            'XLSX support requires the optional [openspout/openspout] package. Install it via `composer require openspout/openspout` or register a custom xlsx driver using Tabula::extendExportDriver().',
        );
    }

    public static function forPdfRenderer(string $renderer, string $package): self
    {
        return new self(
            sprintf(
                'PDF renderer [%s] requires the optional [%s] package. Install it via `composer require %s` or switch to the built-in `pure_php` renderer or register a custom renderer using Tabula::extendPdfRenderer().',
                $renderer,
                $package,
                $package,
            ),
        );
    }
}
