<?php

declare(strict_types=1);

namespace Tabula\Contracts;

/**
 * Optional capability for TableAiDriver implementations that accept a runtime model override (FEAT-48).
 */
interface AiModelOverridable
{
    public function withModel(string $model): static;
}
