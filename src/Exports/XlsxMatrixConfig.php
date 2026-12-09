<?php

declare(strict_types=1);

namespace Tabula\Exports;

use Illuminate\Support\Str;
use Tabula\Support\ContainerConfig;
use Tabula\Support\ScalarNormalizer;

/**
 * Immutable configuration for a companion toggle-matrix worksheet (Matrix_*).
 */
final readonly class XlsxMatrixConfig
{
    private const int HARD_MAX_OPTIONS = 250;

    private const int HARD_MAX_VALIDATION_ROWS = 100000;

    public string $sheetName;

    public int $maxOptions;

    public int $maxValidationRows;

    /** @var list<string> */
    public array $truthyValues;

    /**
     * @param  list<string>  $truthyValues
     */
    public function __construct(
        public string $columnKey,
        string $sheetName = '',
        public ?string $parentKeyColumn = null,
        public string $checkedValue = 'Yes',
        public string $uncheckedValue = '',
        array $truthyValues = ['yes', 'y', 'x', '1', 'true', '✓'],
        int $maxOptions = 100,
        int $maxValidationRows = 1000,
    ) {
        $rawName = trim($sheetName) !== '' ? $sheetName : 'Matrix_'.Str::studly($columnKey);
        $this->sheetName = self::sanitizeSheetName($rawName);
        $this->maxOptions = max(1, min($maxOptions, self::HARD_MAX_OPTIONS));
        $this->maxValidationRows = max(1, min($maxValidationRows, self::HARD_MAX_VALIDATION_ROWS));

        $normalized = [];

        foreach ($truthyValues as $val) {
            $item = mb_strtolower(trim((string) $val), 'UTF-8');

            if ($item !== '' && ! in_array($item, $normalized, true)) {
                $normalized[] = $item;
            }
        }

        $this->truthyValues = $normalized !== [] ? $normalized : ['yes', 'y', 'x', '1', 'true', '✓'];
    }

    public static function sanitizeSheetName(string $sheetName): string
    {
        $cleaned = str_replace(['[', ']', ':', '*', '?', '/', '\\'], '', $sheetName);
        $cleaned = trim($cleaned, " \t\n\r\0\x0B'");

        if ($cleaned === '') {
            $cleaned = 'Matrix';
        }

        if (strcasecmp($cleaned, 'History') === 0 || ! str_starts_with($cleaned, 'Matrix_')) {
            $cleaned = 'Matrix_'.$cleaned;
        }

        $truncated = mb_substr($cleaned, 0, 31, 'UTF-8');
        $truncated = rtrim($truncated, " \t\n\r\0\x0B'");

        return $truncated !== '' && $truncated !== 'Matrix_' ? $truncated : 'Matrix_Sheet';
    }

    public function withSheetName(string $sheetName): self
    {
        return new self(
            columnKey: $this->columnKey,
            sheetName: $sheetName,
            parentKeyColumn: $this->parentKeyColumn,
            checkedValue: $this->checkedValue,
            uncheckedValue: $this->uncheckedValue,
            truthyValues: $this->truthyValues,
            maxOptions: $this->maxOptions,
            maxValidationRows: $this->maxValidationRows,
        );
    }

    public function resolveEffectiveMaxOptions(): int
    {
        $configured = min(
            self::HARD_MAX_OPTIONS,
            ContainerConfig::int('tabula.exports.xlsx.max_matrix_options', 100, 1),
        );

        return max(1, min($this->maxOptions, $configured));
    }

    public function isTruthy(mixed $value): bool
    {
        if ($value === true) {
            return true;
        }

        if ($value === false || $value === null) {
            return false;
        }

        $str = ScalarNormalizer::toNullableString($value);

        if ($str === null) {
            return false;
        }

        $norm = mb_strtolower(trim($str), 'UTF-8');

        if ($norm === '') {
            return false;
        }

        if (in_array($norm, $this->truthyValues, true)) {
            return true;
        }

        $checkedNorm = mb_strtolower(trim($this->checkedValue), 'UTF-8');

        return $checkedNorm !== '' && $norm === $checkedNorm;
    }

    public function isFalsy(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return true;
        }

        $str = ScalarNormalizer::toNullableString($value);

        if ($str === null) {
            return false;
        }

        $norm = mb_strtolower(trim($str), 'UTF-8');

        if ($norm === '' || in_array($norm, ['no', 'n', '0', 'false'], true)) {
            return true;
        }

        $uncheckedNorm = mb_strtolower(trim($this->uncheckedValue), 'UTF-8');

        return $uncheckedNorm !== '' && $norm === $uncheckedNorm;
    }
}
