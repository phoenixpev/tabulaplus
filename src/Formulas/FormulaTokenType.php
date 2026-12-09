<?php

declare(strict_types=1);

namespace Tabula\Formulas;

/**
 * Closed set of lexical token categories supported by the safe formula parser.
 */
enum FormulaTokenType: string
{
    case Number = 'number';
    case String = 'string';
    case Boolean = 'boolean';
    case NullLiteral = 'null';
    case Identifier = 'identifier';
    case BracketedColumn = 'bracketed_column';
    case Operator = 'operator';
    case LParen = 'lparen';
    case RParen = 'rparen';
    case Comma = 'comma';
    case Eof = 'eof';
}
