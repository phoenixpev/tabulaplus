<?php

declare(strict_types=1);

namespace Tabula\Formulas\Ast;

/**
 * Base sealed immutable AST node produced by FormulaParser.
 */
abstract readonly class FormulaNode
{
    public function __construct(
        public int $offset,
        public int $length,
    ) {}
}
