<?php

declare(strict_types=1);

namespace Tabula\Formulas;

/**
 * Immutable lexical token emitted by FormulaLexer with UTF-8 character offsets.
 */
final readonly class FormulaToken
{
    public function __construct(
        public FormulaTokenType $type,
        public string $lexeme,
        public int $offset,
        public int $length,
        public mixed $value = null,
    ) {}
}
