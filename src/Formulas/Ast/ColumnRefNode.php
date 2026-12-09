<?php

declare(strict_types=1);

namespace Tabula\Formulas\Ast;

/**
 * Column reference AST node pointing to a TableBuilder column key.
 */
final readonly class ColumnRefNode extends FormulaNode
{
    public function __construct(
        public string $columnKey,
        int $offset,
        int $length,
    ) {
        parent::__construct($offset, $length);
    }
}
