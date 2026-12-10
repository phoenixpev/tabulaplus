<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable driver response returned by TableAiDriver::suggestImportMapping().
 */
final readonly class AiImportAssistDriverResponse
{
    /**
     * @param  list<array{column_key: string, suggested_header: ?string, confidence: float, reason: string, source?: string}>  $suggestions
     * @param  list<array{column_key: string, header: string, kind: string, description: string, example_before?: string|null, example_after?: string|null, value_map?: array<string, string>}>  $normalizations
     * @param  list<string>  $warnings
     */
    public function __construct(
        public array $suggestions,
        public array $normalizations = [],
        public array $warnings = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        public bool $schemaFallback = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'suggestions' => $this->suggestions,
            'normalizations' => $this->normalizations,
            'warnings' => $this->warnings,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];
    }
}
