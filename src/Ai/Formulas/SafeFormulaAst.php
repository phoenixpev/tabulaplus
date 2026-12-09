<?php

declare(strict_types=1);

namespace Tabula\Ai\Formulas;

/**
 * Immutable parsed AST representation produced by SafeFormulaEngine without eval().
 */
final readonly class SafeFormulaAst
{
    /**
     * @param  array<string, mixed>  $root
     * @param  list<string>  $referencedColumns
     * @param  list<string>  $functionsUsed
     */
    public function __construct(
        public array $root,
        public array $referencedColumns,
        public array $functionsUsed,
        public int $depth,
        public int $nodeCount,
        public string $expression,
    ) {}
}
