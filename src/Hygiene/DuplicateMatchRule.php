<?php

declare(strict_types=1);

namespace Tabula\Hygiene;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Tabula\Enums\DuplicateBlockingStrategy;
use Tabula\Enums\DuplicateNormalizer;
use Tabula\Enums\FuzzyAlgorithm;

/**
 * Immutable rule definition for exact normalized or blocked fuzzy duplicate candidate matching.
 */
final readonly class DuplicateMatchRule
{
    /**
     * @param  'exact'|'fuzzy'  $type
     * @param  list<string>  $columns
     */
    private function __construct(
        public string $key,
        public string $label,
        public string $type,
        public array $columns,
        public DuplicateNormalizer $normalizer,
        public ?FuzzyAlgorithm $algorithm,
        public float $threshold,
        public ?DuplicateBlockingStrategy $blocking,
        public float $weight,
        public bool $allowHashedMasked = false,
    ) {}

    /**
     * @param  string|list<string>  $columns
     */
    public static function exact(
        string $key,
        string|array $columns,
        DuplicateNormalizer|string $normalizer = DuplicateNormalizer::LowerTrim,
        float $weight = 1.0,
        ?string $label = null,
        bool $allowHashedMasked = false,
    ): self {
        $trimmedKey = self::validateKey($key);
        $normalizedColumns = self::normalizeColumns($columns, $trimmedKey);
        $resolvedNormalizer = is_string($normalizer) ? DuplicateNormalizer::from($normalizer) : $normalizer;
        $resolvedWeight = self::validateWeight($weight, $trimmedKey);

        return new self(
            key: $trimmedKey,
            label: $label !== null && trim($label) !== '' ? trim($label) : Str::headline($trimmedKey),
            type: 'exact',
            columns: $normalizedColumns,
            normalizer: $resolvedNormalizer,
            algorithm: null,
            threshold: 1.0,
            blocking: null,
            weight: $resolvedWeight,
            allowHashedMasked: $allowHashedMasked,
        );
    }

    public static function fuzzy(
        string $key,
        string $column,
        FuzzyAlgorithm|string $algorithm = FuzzyAlgorithm::JaroWinkler,
        float $threshold = 0.88,
        DuplicateBlockingStrategy|string $blocking = DuplicateBlockingStrategy::Prefix3,
        float $weight = 1.0,
        ?string $label = null,
    ): self {
        $trimmedKey = self::validateKey($key);
        $trimmedColumn = trim($column);

        if ($trimmedColumn === '') {
            throw new InvalidArgumentException("Duplicate fuzzy rule [{$trimmedKey}] requires a non-empty column.");
        }

        if (! is_finite($threshold) || $threshold <= 0.0 || $threshold > 1.0) {
            throw new InvalidArgumentException("Duplicate fuzzy rule [{$trimmedKey}] threshold must be within (0.0, 1.0].");
        }

        $resolvedAlgorithm = is_string($algorithm) ? FuzzyAlgorithm::from($algorithm) : $algorithm;
        $resolvedBlocking = is_string($blocking) ? DuplicateBlockingStrategy::from($blocking) : $blocking;
        $resolvedWeight = self::validateWeight($weight, $trimmedKey);

        return new self(
            key: $trimmedKey,
            label: $label !== null && trim($label) !== '' ? trim($label) : Str::headline($trimmedKey),
            type: 'fuzzy',
            columns: [$trimmedColumn],
            normalizer: DuplicateNormalizer::LowerTrim,
            algorithm: $resolvedAlgorithm,
            threshold: $threshold,
            blocking: $resolvedBlocking,
            weight: $resolvedWeight,
            allowHashedMasked: false,
        );
    }

    public function isExact(): bool
    {
        return $this->type === 'exact';
    }

    public function isFuzzy(): bool
    {
        return $this->type === 'fuzzy';
    }

    /**
     * @return array{
     *     key: string,
     *     label: string,
     *     type: 'exact'|'fuzzy',
     *     columns: list<string>,
     *     normalizer: string,
     *     algorithm: string|null,
     *     threshold: float,
     *     blocking: string|null,
     *     weight: float,
     * }
     */
    public function toSchema(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'type' => $this->type,
            'columns' => $this->columns,
            'normalizer' => $this->normalizer->value,
            'algorithm' => $this->algorithm?->value,
            'threshold' => $this->threshold,
            'blocking' => $this->blocking?->value,
            'weight' => $this->weight,
        ];
    }

    private static function validateKey(string $key): string
    {
        $trimmed = trim($key);

        if ($trimmed === '') {
            throw new InvalidArgumentException('DuplicateMatchRule key cannot be empty.');
        }

        return $trimmed;
    }

    /**
     * @param  string|list<string>  $columns
     * @return list<string>
     */
    private static function normalizeColumns(string|array $columns, string $key): array
    {
        $raw = is_string($columns) ? [$columns] : $columns;
        $normalized = [];

        foreach ($raw as $column) {
            if (! is_string($column) || trim($column) === '') {
                throw new InvalidArgumentException("Duplicate rule [{$key}] contains an empty or invalid column name.");
            }

            $trimmed = trim($column);

            if (! in_array($trimmed, $normalized, true)) {
                $normalized[] = $trimmed;
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException("Duplicate rule [{$key}] requires at least one column.");
        }

        return $normalized;
    }

    private static function validateWeight(float $weight, string $key): float
    {
        if (! is_finite($weight) || $weight <= 0.0) {
            throw new InvalidArgumentException("Duplicate rule [{$key}] weight must be a positive finite number.");
        }

        return $weight;
    }
}
