<?php

declare(strict_types=1);

namespace Tabula\Formulas;

use Illuminate\Container\Container;
use Tabula\Exceptions\FormulaSyntaxException;
use Tabula\Formulas\Ast\BinaryOpNode;
use Tabula\Formulas\Ast\ColumnRefNode;
use Tabula\Formulas\Ast\FormulaNode;
use Tabula\Formulas\Ast\FunctionCallNode;
use Tabula\Formulas\Ast\LiteralNode;
use Tabula\Formulas\Ast\NullCoalesceNode;
use Tabula\Formulas\Ast\UnaryOpNode;

/**
 * Recursive-descent formula parser building bounded immutable ASTs over allowlisted functions.
 */
final class FormulaParser
{
    /** @var array<string, array{min: int, max: int, signature: string, description: string, sql_compilable: bool}> */
    public const array ALLOWED_FUNCTIONS = [
        'IF' => [
            'min' => 3,
            'max' => 3,
            'signature' => 'IF(condition, thenValue, elseValue)',
            'description' => 'Returns thenValue when condition is truthy, otherwise elseValue.',
            'sql_compilable' => true,
        ],
        'COALESCE' => [
            'min' => 2,
            'max' => 8,
            'signature' => 'COALESCE(a, b, ...)',
            'description' => 'Returns the first non-null argument.',
            'sql_compilable' => true,
        ],
        'ROUND' => [
            'min' => 1,
            'max' => 2,
            'signature' => 'ROUND(number[, decimals])',
            'description' => 'Rounds a number to 0–6 decimal places.',
            'sql_compilable' => true,
        ],
        'ABS' => [
            'min' => 1,
            'max' => 1,
            'signature' => 'ABS(number)',
            'description' => 'Returns the absolute value of a number.',
            'sql_compilable' => true,
        ],
        'MIN' => [
            'min' => 2,
            'max' => 8,
            'signature' => 'MIN(a, b, ...)',
            'description' => 'Returns the smallest non-null argument.',
            'sql_compilable' => true,
        ],
        'MAX' => [
            'min' => 2,
            'max' => 8,
            'signature' => 'MAX(a, b, ...)',
            'description' => 'Returns the largest non-null argument.',
            'sql_compilable' => true,
        ],
        'DAYS_BETWEEN' => [
            'min' => 2,
            'max' => 2,
            'signature' => 'DAYS_BETWEEN(startDate, endDate)',
            'description' => 'Returns signed days (endDate - startDate).',
            'sql_compilable' => true,
        ],
        'CONCAT' => [
            'min' => 2,
            'max' => 8,
            'signature' => 'CONCAT(a, b, ...)',
            'description' => 'Concatenates values into a bounded UTF-8 string.',
            'sql_compilable' => false,
        ],
        'LOWER' => [
            'min' => 1,
            'max' => 1,
            'signature' => 'LOWER(text)',
            'description' => 'Converts text to lowercase.',
            'sql_compilable' => true,
        ],
        'UPPER' => [
            'min' => 1,
            'max' => 1,
            'signature' => 'UPPER(text)',
            'description' => 'Converts text to uppercase.',
            'sql_compilable' => true,
        ],
    ];

    private const int MAX_CACHE_ENTRIES = 256;

    /** @var array<string, FormulaAst> */
    private static array $astCache = [];

    public function __construct(
        private readonly ?int $maxExpressionLength = null,
        private readonly ?int $maxAstDepth = null,
        private readonly ?int $maxAstNodes = null,
    ) {}

    public static function flushCache(): void
    {
        self::$astCache = [];
    }

    /**
     * Return schema documentation descriptors for all 10 allowlisted formula functions.
     *
     * @return list<array{name: string, signature: string, description: string, sql_compilable: bool}>
     */
    public static function functionDocs(): array
    {
        $docs = [];

        foreach (self::ALLOWED_FUNCTIONS as $name => $spec) {
            $docs[] = [
                'name' => $name,
                'signature' => $spec['signature'],
                'description' => $spec['description'],
                'sql_compilable' => $spec['sql_compilable'],
            ];
        }

        return $docs;
    }

    public function parse(string $expression): FormulaAst
    {
        $maxLen = max(1, $this->maxExpressionLength ?? self::configInt('tabula.formulas.max_expression_length', 1024));
        $maxDepth = max(1, $this->maxAstDepth ?? self::configInt('tabula.formulas.max_ast_depth', 12));
        $maxNodes = max(1, $this->maxAstNodes ?? self::configInt('tabula.formulas.max_ast_nodes', 64));
        $cacheKey = hash('sha256', $expression).":{$maxLen}:{$maxDepth}:{$maxNodes}";

        if (isset(self::$astCache[$cacheKey])) {
            $cached = self::$astCache[$cacheKey];
            unset(self::$astCache[$cacheKey]);
            self::$astCache[$cacheKey] = $cached;

            return $cached;
        }

        $tokens = (new FormulaLexer($maxLen))->tokenize($expression);

        $state = [
            'tokens' => $tokens,
            'index' => 0,
            'nodeCount' => 0,
            'maxNodeDepth' => 1,
            'maxParenDepth' => 0,
            'maxAstDepth' => $maxDepth,
            'maxAstNodes' => $maxNodes,
            'referencedColumns' => [],
        ];

        $root = $this->parseNullCoalesce($state, 1, 0);
        $current = $this->currentToken($state);

        if ($current->type !== FormulaTokenType::Eof) {
            throw FormulaSyntaxException::unexpectedToken(
                $current->lexeme !== '' ? $current->lexeme : 'end of input',
                $current->offset,
                $current->length,
            );
        }

        $ast = new FormulaAst(
            root: $root,
            referencedColumns: array_keys($state['referencedColumns']),
            depth: max($state['maxNodeDepth'], $state['maxParenDepth']),
            nodeCount: $state['nodeCount'],
            expression: $expression,
        );

        if (count(self::$astCache) >= self::MAX_CACHE_ENTRIES) {
            array_shift(self::$astCache);
        }

        self::$astCache[$cacheKey] = $ast;

        return $ast;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function parseNullCoalesce(array &$state, int $nodeDepth, int $parenDepth): FormulaNode
    {
        $left = $this->parseLogicalOr($state, $nodeDepth, $parenDepth);

        while ($this->matchOperator($state, ['??']) !== null) {
            $right = $this->parseLogicalOr($state, $nodeDepth + 1, $parenDepth);
            $left = $this->trackNode(
                $state,
                new NullCoalesceNode(
                    left: $left,
                    right: $right,
                    offset: $left->offset,
                    length: ($right->offset + $right->length) - $left->offset,
                ),
                $nodeDepth,
            );
        }

        return $left;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function parseLogicalOr(array &$state, int $nodeDepth, int $parenDepth): FormulaNode
    {
        return $this->parseLeftBinary(
            $state,
            $nodeDepth,
            $parenDepth,
            ['OR'],
            fn (array &$s, int $nd, int $pd): FormulaNode => $this->parseLogicalAnd($s, $nd, $pd),
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function parseLogicalAnd(array &$state, int $nodeDepth, int $parenDepth): FormulaNode
    {
        return $this->parseLeftBinary(
            $state,
            $nodeDepth,
            $parenDepth,
            ['AND'],
            fn (array &$s, int $nd, int $pd): FormulaNode => $this->parseEquality($s, $nd, $pd),
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function parseEquality(array &$state, int $nodeDepth, int $parenDepth): FormulaNode
    {
        return $this->parseLeftBinary(
            $state,
            $nodeDepth,
            $parenDepth,
            ['=', '!='],
            fn (array &$s, int $nd, int $pd): FormulaNode => $this->parseComparison($s, $nd, $pd),
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function parseComparison(array &$state, int $nodeDepth, int $parenDepth): FormulaNode
    {
        return $this->parseLeftBinary(
            $state,
            $nodeDepth,
            $parenDepth,
            ['<', '<=', '>', '>='],
            fn (array &$s, int $nd, int $pd): FormulaNode => $this->parseAdditive($s, $nd, $pd),
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function parseAdditive(array &$state, int $nodeDepth, int $parenDepth): FormulaNode
    {
        return $this->parseLeftBinary(
            $state,
            $nodeDepth,
            $parenDepth,
            ['+', '-'],
            fn (array &$s, int $nd, int $pd): FormulaNode => $this->parseMultiplicative($s, $nd, $pd),
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function parseMultiplicative(array &$state, int $nodeDepth, int $parenDepth): FormulaNode
    {
        return $this->parseLeftBinary(
            $state,
            $nodeDepth,
            $parenDepth,
            ['*', '/', '%'],
            fn (array &$s, int $nd, int $pd): FormulaNode => $this->parseUnary($s, $nd, $pd),
        );
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<string>  $operators
     * @param  callable(array<string, mixed>&, int, int): FormulaNode  $nextLevel
     */
    private function parseLeftBinary(
        array &$state,
        int $nodeDepth,
        int $parenDepth,
        array $operators,
        callable $nextLevel,
    ): FormulaNode {
        $left = $nextLevel($state, $nodeDepth, $parenDepth);

        while (($op = $this->matchOperator($state, $operators)) !== null) {
            $right = $nextLevel($state, $nodeDepth + 1, $parenDepth);
            $left = $this->trackNode(
                $state,
                new BinaryOpNode(
                    operator: $op->lexeme,
                    left: $left,
                    right: $right,
                    offset: $left->offset,
                    length: ($right->offset + $right->length) - $left->offset,
                ),
                $nodeDepth,
            );
        }

        return $left;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function parseUnary(array &$state, int $nodeDepth, int $parenDepth): FormulaNode
    {
        $op = $this->matchOperator($state, ['-', 'NOT']);

        if ($op !== null) {
            $this->assertDepth($state, $nodeDepth, $op->offset, $op->length);
            $operand = $this->parseUnary($state, $nodeDepth + 1, $parenDepth);

            return $this->trackNode(
                $state,
                new UnaryOpNode(
                    operator: $op->lexeme,
                    operand: $operand,
                    offset: $op->offset,
                    length: ($operand->offset + $operand->length) - $op->offset,
                ),
                $nodeDepth,
            );
        }

        return $this->parsePrimary($state, $nodeDepth, $parenDepth);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function parsePrimary(array &$state, int $nodeDepth, int $parenDepth): FormulaNode
    {
        $token = $this->currentToken($state);

        if ($token->type === FormulaTokenType::Number) {
            $this->advanceToken($state);

            return $this->trackNode(
                $state,
                new LiteralNode($token->value, 'number', $token->offset, $token->length),
                $nodeDepth,
            );
        }

        if ($token->type === FormulaTokenType::String) {
            $this->advanceToken($state);

            return $this->trackNode(
                $state,
                new LiteralNode($token->value, 'string', $token->offset, $token->length),
                $nodeDepth,
            );
        }

        if ($token->type === FormulaTokenType::Boolean) {
            $this->advanceToken($state);

            return $this->trackNode(
                $state,
                new LiteralNode((bool) $token->value, 'boolean', $token->offset, $token->length),
                $nodeDepth,
            );
        }

        if ($token->type === FormulaTokenType::NullLiteral) {
            $this->advanceToken($state);

            return $this->trackNode(
                $state,
                new LiteralNode(null, 'null', $token->offset, $token->length),
                $nodeDepth,
            );
        }

        if ($token->type === FormulaTokenType::BracketedColumn) {
            $this->advanceToken($state);
            $colKey = (string) $token->value;
            $state['referencedColumns'][$colKey] = true;

            return $this->trackNode(
                $state,
                new ColumnRefNode($colKey, $token->offset, $token->length),
                $nodeDepth,
            );
        }

        if ($token->type === FormulaTokenType::Identifier) {
            $this->advanceToken($state);

            if ($this->currentToken($state)->type === FormulaTokenType::LParen) {
                return $this->parseFunctionCall($state, $token, $nodeDepth, $parenDepth);
            }

            $colKey = $token->lexeme;
            $state['referencedColumns'][$colKey] = true;

            return $this->trackNode(
                $state,
                new ColumnRefNode($colKey, $token->offset, $token->length),
                $nodeDepth,
            );
        }

        if ($token->type === FormulaTokenType::LParen) {
            $this->advanceToken($state);
            $nextParenDepth = $parenDepth + 1;

            $maxDepth = (int) $state['maxAstDepth'];

            if ($nextParenDepth > $maxDepth) {
                throw FormulaSyntaxException::astDepthExceeded($maxDepth, $token->offset, $token->length);
            }

            if ($nextParenDepth > $state['maxParenDepth']) {
                $state['maxParenDepth'] = $nextParenDepth;
            }

            $inner = $this->parseNullCoalesce($state, $nodeDepth, $nextParenDepth);
            $closing = $this->currentToken($state);

            if ($closing->type !== FormulaTokenType::RParen) {
                throw FormulaSyntaxException::unexpectedToken(
                    $closing->lexeme !== '' ? $closing->lexeme : 'end of input',
                    $closing->offset,
                    max(1, $closing->length),
                    '")"',
                );
            }

            $this->advanceToken($state);

            return $inner;
        }

        throw FormulaSyntaxException::unexpectedToken(
            $token->lexeme !== '' ? $token->lexeme : 'end of input',
            $token->offset,
            max(1, $token->length),
            'a value or expression',
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function parseFunctionCall(
        array &$state,
        FormulaToken $identToken,
        int $nodeDepth,
        int $parenDepth,
    ): FormulaNode {
        $fn = strtoupper($identToken->lexeme);
        $spec = self::ALLOWED_FUNCTIONS[$fn] ?? null;

        if ($spec === null) {
            throw FormulaSyntaxException::unknownFunction($identToken->lexeme, $identToken->offset, $identToken->length);
        }

        $this->assertDepth($state, $nodeDepth, $identToken->offset, $identToken->length);
        $this->advanceToken($state);

        $arguments = [];

        if ($this->currentToken($state)->type !== FormulaTokenType::RParen) {
            while (true) {
                $arguments[] = $this->parseNullCoalesce($state, $nodeDepth + 1, $parenDepth);

                if ($this->currentToken($state)->type !== FormulaTokenType::Comma) {
                    break;
                }

                $this->advanceToken($state);
            }
        }

        $closing = $this->currentToken($state);

        if ($closing->type !== FormulaTokenType::RParen) {
            throw FormulaSyntaxException::unexpectedToken(
                $closing->lexeme !== '' ? $closing->lexeme : 'end of input',
                $closing->offset,
                max(1, $closing->length),
                '")"',
            );
        }

        $this->advanceToken($state);

        $argCount = count($arguments);

        if ($argCount < $spec['min'] || $argCount > $spec['max']) {
            throw FormulaSyntaxException::invalidArity(
                $fn,
                $spec['min'],
                $spec['max'],
                $argCount,
                $identToken->offset,
                ($closing->offset + $closing->length) - $identToken->offset,
            );
        }

        return $this->trackNode(
            $state,
            new FunctionCallNode(
                name: $fn,
                arguments: $arguments,
                offset: $identToken->offset,
                length: ($closing->offset + $closing->length) - $identToken->offset,
            ),
            $nodeDepth,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function currentToken(array &$state): FormulaToken
    {
        /** @var list<FormulaToken> $tokens */
        $tokens = $state['tokens'];
        $index = (int) $state['index'];

        return $tokens[$index] ?? $tokens[count($tokens) - 1];
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function advanceToken(array &$state): FormulaToken
    {
        $token = $this->currentToken($state);

        if ($token->type !== FormulaTokenType::Eof) {
            $state['index']++;
        }

        return $token;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<string>  $operators
     */
    private function matchOperator(array &$state, array $operators): ?FormulaToken
    {
        $token = $this->currentToken($state);

        if ($token->type === FormulaTokenType::Operator && in_array($token->lexeme, $operators, true)) {
            $state['index']++;

            return $token;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function assertDepth(array &$state, int $depth, int $offset, int $length): void
    {
        $maxDepth = (int) $state['maxAstDepth'];

        if ($depth > $maxDepth) {
            throw FormulaSyntaxException::astDepthExceeded($maxDepth, $offset, $length);
        }

        if ($depth > $state['maxNodeDepth']) {
            $state['maxNodeDepth'] = $depth;
        }
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function trackNode(array &$state, FormulaNode $node, int $depth): FormulaNode
    {
        $this->assertDepth($state, $depth, $node->offset, $node->length);
        $state['nodeCount']++;
        $maxNodes = (int) $state['maxAstNodes'];

        if ($state['nodeCount'] > $maxNodes) {
            throw FormulaSyntaxException::astNodeLimitExceeded($maxNodes, $node->offset, $node->length);
        }

        return $node;
    }

    private static function configInt(string $key, int $default): int
    {
        $container = Container::getInstance();

        if (! $container->bound('config')) {
            return $default;
        }

        $val = $container->make('config')->get($key);

        return is_numeric($val) ? (int) $val : $default;
    }
}
