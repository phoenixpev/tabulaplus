<?php

declare(strict_types=1);

namespace Tabula\Formulas\Ast;

/**
 * Allowlisted pure function invocation AST node.
 */
final readonly class FunctionCallNode extends FormulaNode
{
    /**
     * @param  list<FormulaNode>  $arguments
     */
    public function __construct(
        public string $name,
        public array $arguments,
        int $offset,
        int $length,
    ) {
        parent::__construct($offset, $length);
    }
}
