<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiSavedViewDriverResponse;
use Tabula\Ai\DTO\AiSavedViewRequest;

/**
 * Optional capability interface for TableAiDriver implementations that support
 * proposing natural-language Saved View creations and updates (FEAT-17).
 */
interface SupportsAiSavedViews
{
    /**
     * Translate a natural-language user prompt into a structured Saved View proposal.
     * Implementations MUST NOT persist views directly.
     */
    public function proposeSavedView(AiSavedViewRequest $request): AiSavedViewDriverResponse;
}
