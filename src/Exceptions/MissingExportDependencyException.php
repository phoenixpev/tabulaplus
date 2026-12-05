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
}
