<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Exports\Pdf\PdfDocument;

/**
 * Pluggable PDF rendering engine transforming a structured PdfDocument into binary PDF output.
 */
interface PdfRenderer
{
    public function name(): string;

    public function renderToFile(string $localPath, PdfDocument $document): void;

    public function renderToString(PdfDocument $document): string;
}
