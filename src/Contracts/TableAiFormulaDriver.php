<?php

declare(strict_types=1);

namespace Tabula\Contracts;

use Tabula\Ai\DTO\AiFormulaDriverResponse;
use Tabula\Ai\DTO\AiFormulaRequest;

/**
 * Optional capability interface for TableAiDriver implementations that support
 * schema-constrained safe formula column authoring (FEAT-18).
 */
interface TableAiFormulaDriver
{
    /**
     * Translate a natural-language user prompt into a candidate formula column definition
     * constrained strictly to the allowlisted referenceable columns and 10 AST functions.
     */
    public function authorFormula(AiFormulaRequest $request): AiFormulaDriverResponse;
}
