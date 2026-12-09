<?php

declare(strict_types=1);

namespace Tabula\Exceptions;

use InvalidArgumentException;
use Throwable;

/**
 * Thrown when a user-defined formula fails lexical, syntactic, arity, or resource-cap validation.
 */
final class FormulaSyntaxException extends InvalidArgumentException
{
    public function __construct(
        string $message,
        public readonly int $offset = 0,
        public readonly int $length = 0,
        public readonly string $diagnosticCode = 'syntax_error',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public static function emptyExpression(): self
    {
        return new self('Formula expression cannot be empty.', 0, 0, 'empty_expression');
    }

    public static function expressionTooLong(int $actualLength, int $maxLength): self
    {
        return new self(
            sprintf('Formula expression length (%d) exceeds the maximum allowed (%d characters).', $actualLength, $maxLength),
            $maxLength,
            max(1, $actualLength - $maxLength),
            'expression_too_long',
        );
    }

    public static function invalidEncoding(): self
    {
        return new self('Formula expression must be valid UTF-8 text.', 0, 0, 'invalid_encoding');
    }

    public static function unexpectedCharacter(string $char, int $offset, int $length = 1): self
    {
        return new self(
            sprintf('Unexpected token [%s] at position %d.', $char, $offset),
            $offset,
            $length,
            'unexpected_token',
        );
    }

    public static function unterminatedString(int $offset, int $length = 1): self
    {
        return new self(
            sprintf('Unterminated string literal starting at position %d.', $offset),
            $offset,
            $length,
            'unterminated_string',
        );
    }

    public static function invalidColumnReference(string $lexeme, int $offset, int $length): self
    {
        return new self(
            sprintf('Invalid bracketed column reference [%s] at position %d.', $lexeme, $offset),
            $offset,
            $length,
            'invalid_column_reference',
        );
    }

    public static function unexpectedToken(string $lexeme, int $offset, int $length, ?string $expected = null): self
    {
        $suffix = $expected !== null ? " Expected {$expected}." : '';

        return new self(
            sprintf('Unexpected [%s] at position %d.%s', $lexeme, $offset, $suffix),
            $offset,
            $length,
            'unexpected_token',
        );
    }

    public static function unknownFunction(string $name, int $offset, int $length): self
    {
        return new self(
            sprintf('Function [%s] is not in the allowlisted formula function library.', strtoupper($name)),
            $offset,
            $length,
            'unknown_function',
        );
    }

    public static function invalidArity(string $name, int $min, int $max, int $actual, int $offset, int $length): self
    {
        $expected = $min === $max
            ? "exactly {$min}"
            : "between {$min} and {$max}";

        return new self(
            sprintf('Function [%s] expects %s arguments; %d given.', strtoupper($name), $expected, $actual),
            $offset,
            $length,
            'invalid_arity',
        );
    }

    public static function astDepthExceeded(int $maxDepth, int $offset, int $length = 1): self
    {
        return new self(
            sprintf('Formula nesting exceeds maximum AST depth of %d.', $maxDepth),
            $offset,
            $length,
            'ast_depth_exceeded',
        );
    }

    public static function astNodeLimitExceeded(int $maxNodes, int $offset, int $length = 1): self
    {
        return new self(
            sprintf('Formula complexity exceeds maximum AST node limit of %d.', $maxNodes),
            $offset,
            $length,
            'ast_node_limit_exceeded',
        );
    }
}
