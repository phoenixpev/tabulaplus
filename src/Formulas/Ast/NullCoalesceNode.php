<?php

declare(strict_types=1);

namespace Tabula\Formulas\Ast;

/**
 * Null-coalescing ('??') AST node evaluating right operand lazily only when left is null.
 */
final readonly class NullCoalesceNode extends FormulaNode
{
    public function __construct(
        public FormulaNode $left,
        public FormulaNode $right,
        int $offset,
        int $length,
    ) {
        parent::__construct($offset, $length);
    }
}
