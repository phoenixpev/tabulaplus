<?php

declare(strict_types=1);

namespace Tabula\Formulas\Ast;

/**
 * Binary operator AST node covering arithmetic, comparison, and boolean operators.
 */
final readonly class BinaryOpNode extends FormulaNode
{
    public function __construct(
        public string $operator,
        public FormulaNode $left,
        public FormulaNode $right,
        int $offset,
        int $length,
    ) {
        parent::__construct($offset, $length);
    }
}
