<?php

declare(strict_types=1);

namespace Tabula\Formulas;

use Tabula\Exceptions\FormulaSyntaxException;

/**
 * Single-pass UTF-8 tokenizer for safe formula expressions with character offset tracking.
 */
final class FormulaLexer
{
    public function __construct(
        private readonly int $maxExpressionLength = 1024,
    ) {}

    /**
     * Tokenize a raw formula string into a stream terminated by Eof.
     *
     * @return list<FormulaToken>
     */
    public function tokenize(string $expression): array
    {
        if (! mb_check_encoding($expression, 'UTF-8')) {
            throw FormulaSyntaxException::invalidEncoding();
        }

        $length = mb_strlen($expression, 'UTF-8');

        if ($length > $this->maxExpressionLength) {
            throw FormulaSyntaxException::expressionTooLong($length, $this->maxExpressionLength);
        }

        if (trim($expression) === '') {
            throw FormulaSyntaxException::emptyExpression();
        }

        $chars = preg_split('//u', $expression, -1, PREG_SPLIT_NO_EMPTY);

        if ($chars === false) {
            throw FormulaSyntaxException::invalidEncoding();
        }

        $tokens = [];
        $count = count($chars);
        $pos = 0;

        while ($pos < $count) {
            $ch = $chars[$pos];

            if (preg_match('/^\s$/u', $ch) === 1) {
                $pos++;

                continue;
            }

            $next = $chars[$pos + 1] ?? null;

            // Explicitly block SQL comment markers before single-char operator scanning.
            if ($ch === '-' && $next === '-') {
                throw FormulaSyntaxException::unexpectedCharacter('--', $pos, 2);
            }

            if ($ch === '/' && $next === '*') {
                throw FormulaSyntaxException::unexpectedCharacter('/*', $pos, 2);
            }

            // Two-character operators
            if ($ch === '?' && $next === '?') {
                $tokens[] = new FormulaToken(FormulaTokenType::Operator, '??', $pos, 2);
                $pos += 2;

                continue;
            }

            if ($ch === '!' && $next === '=') {
                $tokens[] = new FormulaToken(FormulaTokenType::Operator, '!=', $pos, 2);
                $pos += 2;

                continue;
            }

            if ($ch === '<' && $next === '=') {
                $tokens[] = new FormulaToken(FormulaTokenType::Operator, '<=', $pos, 2);
                $pos += 2;

                continue;
            }

            if ($ch === '>' && $next === '=') {
                $tokens[] = new FormulaToken(FormulaTokenType::Operator, '>=', $pos, 2);
                $pos += 2;

                continue;
            }

            // Single-character operators and punctuation
            if (in_array($ch, ['+', '-', '*', '/', '%', '<', '>', '='], true)) {
                $tokens[] = new FormulaToken(FormulaTokenType::Operator, $ch, $pos, 1);
                $pos++;

                continue;
            }

            if ($ch === '(') {
                $tokens[] = new FormulaToken(FormulaTokenType::LParen, '(', $pos, 1);
                $pos++;

                continue;
            }

            if ($ch === ')') {
                $tokens[] = new FormulaToken(FormulaTokenType::RParen, ')', $pos, 1);
                $pos++;

                continue;
            }

            if ($ch === ',') {
                $tokens[] = new FormulaToken(FormulaTokenType::Comma, ',', $pos, 1);
                $pos++;

                continue;
            }

            // Quoted string literal
            if ($ch === "'" || $ch === '"') {
                [$token, $nextPos] = $this->readString($chars, $pos, $count, $ch);
                $tokens[] = $token;
                $pos = $nextPos;

                continue;
            }

            // Bracketed column reference: [column_key]
            if ($ch === '[') {
                [$token, $nextPos] = $this->readBracketedColumn($chars, $pos, $count);
                $tokens[] = $token;
                $pos = $nextPos;

                continue;
            }

            // Numeric literal
            if (preg_match('/^[0-9]$/', $ch) === 1) {
                [$token, $nextPos] = $this->readNumber($chars, $pos, $count);
                $tokens[] = $token;
                $pos = $nextPos;

                continue;
            }

            // Identifier / keyword / function name
            if (preg_match('/^[A-Za-z_]$/', $ch) === 1) {
                [$token, $nextPos] = $this->readIdentifier($chars, $pos, $count);
                $tokens[] = $token;
                $pos = $nextPos;

                continue;
            }

            throw FormulaSyntaxException::unexpectedCharacter($ch, $pos, 1);
        }

        if ($tokens === []) {
            throw FormulaSyntaxException::emptyExpression();
        }

        $tokens[] = new FormulaToken(FormulaTokenType::Eof, '', $count, 0);

        return $tokens;
    }

    /**
     * @param  list<string>  $chars
     * @return array{0: FormulaToken, 1: int}
     */
    private function readString(array $chars, int $start, int $count, string $quote): array
    {
        $pos = $start + 1;
        $buffer = '';

        while ($pos < $count) {
            $ch = $chars[$pos];

            if ($ch === $quote) {
                $pos++;
                $lexeme = implode('', array_slice($chars, $start, $pos - $start));

                return [
                    new FormulaToken(FormulaTokenType::String, $lexeme, $start, $pos - $start, $buffer),
                    $pos,
                ];
            }

            if ($ch === '\\') {
                $pos++;

                if ($pos >= $count) {
                    throw FormulaSyntaxException::unterminatedString($start, $pos - $start);
                }

                $escaped = $chars[$pos];
                $buffer .= match ($escaped) {
                    '\\', "'", '"' => $escaped,
                    'n' => "\n",
                    'r' => "\r",
                    't' => "\t",
                    default => throw FormulaSyntaxException::unexpectedCharacter('\\'.$escaped, $pos - 1, 2),
                };
                $pos++;

                continue;
            }

            $buffer .= $ch;
            $pos++;
        }

        throw FormulaSyntaxException::unterminatedString($start, $count - $start);
    }

    /**
     * @param  list<string>  $chars
     * @return array{0: FormulaToken, 1: int}
     */
    private function readBracketedColumn(array $chars, int $start, int $count): array
    {
        $pos = $start + 1;
        $inner = '';

        while ($pos < $count && $chars[$pos] !== ']') {
            $inner .= $chars[$pos];
            $pos++;
        }

        if ($pos >= $count) {
            throw FormulaSyntaxException::invalidColumnReference(
                implode('', array_slice($chars, $start, $count - $start)),
                $start,
                $count - $start,
            );
        }

        $pos++;
        $length = $pos - $start;
        $lexeme = implode('', array_slice($chars, $start, $length));

        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $inner) !== 1 || str_starts_with($inner, '__')) {
            throw FormulaSyntaxException::invalidColumnReference($lexeme, $start, $length);
        }

        return [
            new FormulaToken(FormulaTokenType::BracketedColumn, $lexeme, $start, $length, $inner),
            $pos,
        ];
    }

    /**
     * @param  list<string>  $chars
     * @return array{0: FormulaToken, 1: int}
     */
    private function readNumber(array $chars, int $start, int $count): array
    {
        $pos = $start;
        $raw = '';
        $hasDot = false;

        while ($pos < $count && preg_match('/^[0-9]$/', $chars[$pos]) === 1) {
            $raw .= $chars[$pos];
            $pos++;
        }

        if ($pos < $count && $chars[$pos] === '.') {
            $next = $chars[$pos + 1] ?? null;

            if ($next === null || preg_match('/^[0-9]$/', $next) !== 1) {
                throw FormulaSyntaxException::unexpectedCharacter('.', $pos, 1);
            }

            $hasDot = true;
            $raw .= '.';
            $pos++;

            while ($pos < $count && preg_match('/^[0-9]$/', $chars[$pos]) === 1) {
                $raw .= $chars[$pos];
                $pos++;
            }
        }

        if ($pos < $count && preg_match('/^[A-Za-z_.]$/', $chars[$pos]) === 1) {
            throw FormulaSyntaxException::unexpectedCharacter($chars[$pos], $pos, 1);
        }

        $value = $hasDot ? (float) $raw : ($raw + 0);

        return [
            new FormulaToken(FormulaTokenType::Number, $raw, $start, $pos - $start, $value),
            $pos,
        ];
    }

    /**
     * @param  list<string>  $chars
     * @return array{0: FormulaToken, 1: int}
     */
    private function readIdentifier(array $chars, int $start, int $count): array
    {
        $pos = $start;
        $ident = '';

        while ($pos < $count && preg_match('/^[A-Za-z0-9_]$/', $chars[$pos]) === 1) {
            $ident .= $chars[$pos];
            $pos++;
        }

        $length = $pos - $start;

        if (str_starts_with($ident, '__')) {
            throw FormulaSyntaxException::unexpectedToken($ident, $start, $length);
        }

        $upper = strtoupper($ident);

        if ($upper === 'TRUE' || $upper === 'FALSE') {
            return [
                new FormulaToken(FormulaTokenType::Boolean, $ident, $start, $length, $upper === 'TRUE'),
                $pos,
            ];
        }

        if ($upper === 'NULL') {
            return [
                new FormulaToken(FormulaTokenType::NullLiteral, $ident, $start, $length, null),
                $pos,
            ];
        }

        if (in_array($upper, ['AND', 'OR', 'NOT'], true)) {
            return [
                new FormulaToken(FormulaTokenType::Operator, $upper, $start, $length),
                $pos,
            ];
        }

        return [
            new FormulaToken(FormulaTokenType::Identifier, $ident, $start, $length, $ident),
            $pos,
        ];
    }
}
