<?php

declare(strict_types=1);

namespace Tabula\Formulas\Ast;

/**
 * Constant scalar literal AST node (number, string, boolean, or null).
 */
final readonly class LiteralNode extends FormulaNode
{
    public function __construct(
        public mixed $value,
        public string $valueType,
        int $offset,
        int $length,
    ) {
        parent::__construct($offset, $length);
    }
}
