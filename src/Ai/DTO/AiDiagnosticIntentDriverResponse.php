<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Immutable raw driver response returned by DiagnosticsAiDriver::extractDiagnosticIntent() prior to PHP verification.
 */
final readonly class AiDiagnosticIntentDriverResponse
{
    /**
     * @param  list<array{column: string, operator: string, value: string}>  $lookup
     */
    public function __construct(
        public string $mode,
        public array $lookup = [],
        public ?string $actionKey = null,
        public ?string $actionScope = null,
        public float $confidence = 1.0,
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
            'mode' => $this->mode,
            'lookup' => $this->lookup,
            'action_key' => $this->actionKey,
            'action_scope' => $this->actionScope,
            'confidence' => $this->confidence,
            'usage' => $this->usage?->toArray(),
            'model' => $this->model,
        ];
    }
}
