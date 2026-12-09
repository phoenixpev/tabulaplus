<?php

declare(strict_types=1);

namespace Tabula\Formulas;

use Tabula\Formulas\Ast\FormulaNode;

/**
 * Immutable parsed formula AST wrapper with static analysis metadata.
 */
final readonly class FormulaAst
{
    /**
     * @param  list<string>  $referencedColumns
     */
    public function __construct(
        public FormulaNode $root,
        public array $referencedColumns,
        public int $depth,
        public int $nodeCount,
        public string $expression,
    ) {}
}
