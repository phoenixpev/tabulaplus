<?php

declare(strict_types=1);

namespace Tabula\Exports;

/**
 * Immutable OOXML <sheetViews> frozen-header and <autoFilter> descriptor for a worksheet.
 */
final readonly class XlsxSheetViewOptions
{
    public function __construct(
        public bool $freezeHeaderRow = false,
        public int $headerRowIndex = 1,
        public ?string $autoFilterRef = null,
    ) {}
}
