<?php

declare(strict_types=1);

namespace Tabula\Exports;

use InvalidArgumentException;
use Tabula\Support\ContainerConfig;

/**
 * Immutable configuration describing multi-slot dropdown expansion rules for XLSX and CSV exports/imports.
 */
final readonly class XlsxSlotConfig
{
    private const int HARD_MAX_SLOTS = 100;

    /** @var list<string> */
    private const array VALID_OVERFLOW_MODES = ['truncate', 'join_last', 'error'];

    public int $minSlots;

    public ?int $maxSlots;

    public string $headerPattern;

    public string $overflow;

    public function __construct(
        int $minSlots = 3,
        ?int $maxSlots = null,
        public bool $autoExpand = true,
        string $headerPattern = '{label} [{n}]',
        public bool $allowDuplicates = false,
        string $overflow = 'join_last',
    ) {
        if ($minSlots < 1) {
            throw new InvalidArgumentException("XlsxSlotConfig minSlots must be at least 1, [{$minSlots}] given.");
        }

        if ($maxSlots !== null && $maxSlots < 1) {
            throw new InvalidArgumentException("XlsxSlotConfig maxSlots must be at least 1, [{$maxSlots}] given.");
        }

        if (trim($headerPattern) === '') {
            throw new InvalidArgumentException('XlsxSlotConfig headerPattern must not be empty.');
        }

        if (! in_array($overflow, self::VALID_OVERFLOW_MODES, true)) {
            throw new InvalidArgumentException("XlsxSlotConfig overflow must be one of truncate, join_last, or error; [{$overflow}] given.");
        }

        $this->minSlots = $minSlots;
        $this->maxSlots = $maxSlots;
        $this->headerPattern = $headerPattern;
        $this->overflow = $overflow;
    }

    public function formatHeader(string $label, string $key, int $n): string
    {
        return strtr($this->headerPattern, [
            '{label}' => $label,
            '{key}' => $key,
            '{n}' => (string) $n,
        ]);
    }

    public function resolveEffectiveMaxSlots(): int
    {
        $configuredMax = min(
            self::HARD_MAX_SLOTS,
            ContainerConfig::int('tabula.exports.xlsx.max_slots', 50, 1),
        );

        if ($this->maxSlots === null) {
            return $configuredMax;
        }

        return max(1, min($this->maxSlots, $configuredMax, self::HARD_MAX_SLOTS));
    }

    public function resolveEffectiveMinSlots(): int
    {
        return min($this->minSlots, $this->resolveEffectiveMaxSlots());
    }
}
