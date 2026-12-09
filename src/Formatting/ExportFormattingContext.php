<?php

declare(strict_types=1);

namespace Tabula\Formatting;

use Carbon\CarbonImmutable;
use Tabula\Enums\FormattingMergeStrategy;
use Tabula\Enums\FormattingPrecedence;

/**
 * Immutable conditional formatting context passed to styled export drivers via ExportDriver::withOptions().
 */
final readonly class ExportFormattingContext
{
    /**
     * @param  list<array<string, mixed>>  $rules  Sanitized rules for the requesting user and export-safe non-sensitive columns
     * @param  array<string, array<string, mixed>>  $fieldsByKey
     */
    public function __construct(
        public array $rules,
        public array $fieldsByKey,
        public FormattingPrecedence $precedence,
        public FormattingMergeStrategy $mergeStrategy,
        public CarbonImmutable $now,
        public string $timezone,
    ) {}
}
