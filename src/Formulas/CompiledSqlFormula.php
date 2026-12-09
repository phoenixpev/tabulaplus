<?php

declare(strict_types=1);

namespace Tabula\Formulas;

/**
 * Parameterized SQL compilation result holding portable SQL and bound parameter values.
 */
final readonly class CompiledSqlFormula
{
    /**
     * @param  list<mixed>  $bindings
     */
    public function __construct(
        public string $sql,
        public array $bindings = [],
    ) {}
}
