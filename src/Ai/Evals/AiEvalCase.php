<?php

declare(strict_types=1);

namespace Tabula\Ai\Evals;

/**
 * Immutable golden prompt evaluation case parsed from a dataset JSON file.
 */
final readonly class AiEvalCase
{
    /**
     * @param  array<string, mixed>  $fake
     * @param  array<string, mixed>  $expect
     */
    public function __construct(
        public string $id,
        public string $table,
        public string $capability,
        public string $prompt,
        public array $fake = [],
        public array $expect = [],
    ) {}
}
