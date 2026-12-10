<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Untrusted structured output returned from TableAiActionDriver::proposeAction() prior to PHP allowlist validation.
 */
final readonly class AiActionDriverResponse
{
    /**
     * @param  array<string, mixed>|null  $targetQuery
     * @param  array<string, mixed>  $inputValues
     * @param  list<string>  $ambiguities
     */
    public function __construct(
        public string $actionKey,
        public string $scope,
        public string $targetMode,
        public ?array $targetQuery = null,
        public array $inputValues = [],
        public string $explanation = '',
        public float $confidence = 0.0,
        public array $ambiguities = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
        public bool $schemaFallback = false,
    ) {}
}
