<?php

declare(strict_types=1);

namespace Tabula\Ai\DTO;

/**
 * Untrusted driver response for stage-1 intent routing before PHP allowlist intersection and sanitization.
 */
final readonly class AiIntentRouteDriverResponse
{
    /**
     * @param  list<array{capability: string, confidence?: float, reason?: string}>  $capabilities
     * @param  list<string>  $alternatives
     */
    public function __construct(
        public array $capabilities,
        public string $reason = '',
        public array $alternatives = [],
        public ?AiTokenUsage $usage = null,
        public ?string $model = null,
    ) {}
}
