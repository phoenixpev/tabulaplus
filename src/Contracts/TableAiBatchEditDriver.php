<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiBatchEditDriverResponse;
use Tabula\Ai\DTO\AiBatchEditRequest;

/**
 * Optional capability interface for TableAiDriver implementations that support
 * schema-constrained batch cell edit staging (FEAT-15).
 *
 * Kept separate from TableAiDriver to guarantee 100% backwards compatibility
 * with existing custom drivers.
 */
interface TableAiBatchEditDriver extends TableAiDriver
{
    /**
     * Translate a natural-language edit instruction into a target row query
     * and allowlisted editable-column changes without writing to the database.
     */
    public function proposeBatchEdits(AiBatchEditRequest $request): AiBatchEditDriverResponse;
}
