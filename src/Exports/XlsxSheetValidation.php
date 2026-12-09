<?php

declare(strict_types=1);

namespace Tabula\Exports;

/**
 * Immutable OOXML <dataValidation> descriptor supporting arbitrary target worksheets, column ranges, and formula sources.
 */
final readonly class XlsxSheetValidation
{
    public function __construct(
        public int $startColumnIndex,
        public int $endColumnIndex,
        public int $firstDataRow,
        public int $lastDataRow,
        public string $formulaSheetName,
        public int $formulaColumnIndex = 0,
        public int $formulaFirstRow = 2,
        public int $formulaLastRow = 2,
        public bool $allowMultiple = false,
        public ?string $promptTitle = null,
        public ?string $promptMessage = null,
        public ?string $errorTitle = null,
        public ?string $errorMessage = null,
    ) {}
}
