<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Sanitized input payload sent to TableAiActionDriver::proposeAction() containing zero row values or raw keys.
 */
final readonly class AiActionRequest
{
    /**
     * @param  array<string, mixed>  $currentState
     */
    public function __construct(
        public string $tableName,
        public string $prompt,
        public AiTableSchema $schema,
        public AiActionCatalog $catalog,
        public array $currentState = [],
        public bool $hasActiveSelection = false,
        public int $activeSelectionCount = 0,
        public bool $hasContextRow = false,
        public int $maxOutputTokens = 1024,
    ) {}
}
