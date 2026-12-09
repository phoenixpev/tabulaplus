<?php

declare(strict_types=1);

namespace Tabula\Formulas\Ast;

/**
 * Unary prefix operator AST node ('-' or 'NOT').
 */
final readonly class UnaryOpNode extends FormulaNode
{
    public function __construct(
        public string $operator,
        public FormulaNode $operand,
        int $offset,
        int $length,
    ) {
        parent::__construct($offset, $length);
    }
}
