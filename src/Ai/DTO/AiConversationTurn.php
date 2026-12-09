<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable, server-sanitized prior turn in a client-held multi-turn AI refinement thread.
 */
final readonly class AiConversationTurn
{
    /**
     * @param  array<string, mixed>  $appliedPatch
     */
    public function __construct(
        public string $prompt,
        public string $appliedExplanation,
        public array $appliedPatch,
    ) {}

    /**
     * @return array{prompt: string, applied_explanation: string, applied_patch: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'prompt' => $this->prompt,
            'applied_explanation' => $this->appliedExplanation,
            'applied_patch' => $this->appliedPatch,
        ];
    }

    /**
     * Canonical recursively key-sorted representation for deterministic cache-key hashing.
     *
     * @return array{applied_explanation: string, applied_patch: array<string, mixed>, prompt: string}
     */
    public function toCanonicalArray(): array
    {
        /** @var array<string, mixed> $sortedPatch */
        $sortedPatch = self::sortKeysRecursive($this->appliedPatch);

        return [
            'applied_explanation' => $this->appliedExplanation,
            'applied_patch' => $sortedPatch,
            'prompt' => $this->prompt,
        ];
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function sortKeysRecursive(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(
                static fn (mixed $item): mixed => is_array($item) ? self::sortKeysRecursive($item) : $item,
                $value,
            );
        }

        ksort($value);

        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::sortKeysRecursive($v);
            }
        }

        return $value;
    }
}
