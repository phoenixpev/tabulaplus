<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiFormattingDriverResponse;
use Tabula\Ai\DTO\AiFormattingRequest;

/**
 * Optional capability interface for TableAiDriver implementations that support
 * schema-constrained conditional formatting rule generation (FEAT-16).
 */
interface ConditionalFormattingAiDriver extends TableAiDriver
{
    /**
     * Translate a natural-language user prompt into candidate FEAT-06 ConditionalFormattingRule payloads.
     */
    public function proposeFormattingRules(AiFormattingRequest $request): AiFormattingDriverResponse;
}
