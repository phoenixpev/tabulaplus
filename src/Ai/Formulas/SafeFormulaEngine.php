<?php

declare(strict_types=1);

namespace Tabula\Ai\Formulas;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Tabula\Support\ScalarNormalizer;
use Throwable;

/**
 * Zero-eval UTF-8 lexer, recursive-descent AST parser, complexity guard, and PHP evaluator
 * for safe formula columns when FEAT-08's FormulaParser/FormulaEvaluator are not present.
 */
final class SafeFormulaEngine
{
    /**
     * Closed 10-function catalog aligned 1:1 with FEAT-08's FormulaParser specification.
     *
     * @var array<string, array{
     *     name: string,
     *     signature: string,
     *     min_args: int,
     *     max_args: int,
     *     description: string,
     *     sql_compilable: bool,
     * }>
     */
    public const array FUNCTION_SPECS = [
        'IF' => [
            'name' => 'IF',
            'signature' => 'IF(condition, then_value, else_value)',
            'min_args' => 3,
            'max_args' => 3,
            'description' => 'Return then_value when condition is truthy, otherwise else_value.',
            'sql_compilable' => true,
        ],
        'COALESCE' => [
            'name' => 'COALESCE',
            'signature' => 'COALESCE(a, b, ...)',
            'min_args' => 2,
            'max_args' => 8,
            'description' => 'Return the first non-null argument.',
            'sql_compilable' => true,
        ],
        'ROUND' => [
            'name' => 'ROUND',
            'signature' => 'ROUND(number[, decimals])',
            'min_args' => 1,
            'max_args' => 2,
            'description' => 'Round number to the specified decimal places (0 to 6).',
            'sql_compilable' => true,
        ],
        'ABS' => [
            'name' => 'ABS',
            'signature' => 'ABS(number)',
            'min_args' => 1,
            'max_args' => 1,
            'description' => 'Return the absolute value of number.',
            'sql_compilable' => true,
        ],
        'MIN' => [
            'name' => 'MIN',
            'signature' => 'MIN(a, b, ...)',
            'min_args' => 2,
            'max_args' => 8,
            'description' => 'Return the smallest non-null argument.',
            'sql_compilable' => true,
        ],
        'MAX' => [
            'name' => 'MAX',
            'signature' => 'MAX(a, b, ...)',
            'min_args' => 2,
            'max_args' => 8,
            'description' => 'Return the largest non-null argument.',
            'sql_compilable' => true,
        ],
        'DAYS_BETWEEN' => [
            'name' => 'DAYS_BETWEEN',
            'signature' => 'DAYS_BETWEEN(start_date, end_date)',
            'min_args' => 2,
            'max_args' => 2,
            'description' => 'Return signed number of days between start_date and end_date.',
            'sql_compilable' => true,
        ],
        'CONCAT' => [
            'name' => 'CONCAT',
            'signature' => 'CONCAT(a, b, ...)',
            'min_args' => 2,
            'max_args' => 8,
            'description' => 'Concatenate values into a plain text string.',
            'sql_compilable' => false,
        ],
        'LOWER' => [
            'name' => 'LOWER',
            'signature' => 'LOWER(text)',
            'min_args' => 1,
            'max_args' => 1,
            'description' => 'Convert text to lowercase.',
            'sql_compilable' => true,
        ],
        'UPPER' => [
            'name' => 'UPPER',
            'signature' => 'UPPER(text)',
            'min_args' => 1,
            'max_args' => 1,
            'description' => 'Convert text to uppercase.',
            'sql_compilable' => true,
        ],
    ];

    /**
     * @return list<array{
     *     name: string,
     *     signature: string,
     *     min_args: int,
     *     max_args: int,
     *     description: string,
     *     sql_compilable: bool,
     * }>
     */
    public static function functionCatalog(): array
    {
        return array_values(self::FUNCTION_SPECS);
    }

    public function parse(
        string $expression,
        int $maxExpressionLength = 1024,
        int $maxAstDepth = 12,
        int $maxAstNodes = 64,
    ): SafeFormulaAst {
        if (preg_match('//u', $expression) !== 1) {
            throw new InvalidArgumentException('Formula expression contains invalid UTF-8.');
        }

        if (trim($expression) === '') {
            throw new InvalidArgumentException('Formula expression cannot be empty.');
        }

        if (mb_strlen($expression, 'UTF-8') > $maxExpressionLength) {
            throw new InvalidArgumentException("Formula expression exceeds maximum length of {$maxExpressionLength} characters.");
        }

        $tokens = $this->tokenize($expression);

        $state = new class($tokens, $maxAstDepth, $maxAstNodes)
        {
            public int $pos = 0;

            public int $nodeCount = 0;

            /** @var array<string, true> */
            public array $referencedColumns = [];

            /** @var array<string, true> */
            public array $functionsUsed = [];

            /**
             * @param  list<array{type: string, value: mixed, offset: int}>  $tokens
             */
            public function __construct(
                public readonly array $tokens,
                public readonly int $maxAstDepth,
                public readonly int $maxAstNodes,
            ) {}

            /**
             * @return array{type: string, value: mixed, offset: int}
             */
            public function peek(int $offset = 0): array
            {
                return $this->tokens[$this->pos + $offset] ?? ['type' => 'EOF', 'value' => null, 'offset' => -1];
            }

            /**
             * @return array{type: string, value: mixed, offset: int}
             */
            public function advance(): array
            {
                $tok = $this->peek();
                $this->pos++;

                return $tok;
            }

            public function bumpNodeCount(): void
            {
                $this->nodeCount++;

                if ($this->nodeCount > $this->maxAstNodes) {
                    throw new InvalidArgumentException("Formula exceeds maximum AST node count ({$this->maxAstNodes}).");
                }
            }

            public function assertDepth(int $depth): void
            {
                if ($depth > $this->maxAstDepth) {
                    throw new InvalidArgumentException("Formula exceeds maximum AST nesting depth ({$this->maxAstDepth}).");
                }
            }
        };

        $root = $this->parseNullCoalesce($state, 1);

        if ($state->peek()['type'] !== 'EOF') {
            $unexpected = $state->peek();
            $tokenRepr = is_scalar($unexpected['value']) ? (string) $unexpected['value'] : $unexpected['type'];

            throw new InvalidArgumentException("Unexpected trailing token [{$tokenRepr}] at offset {$unexpected['offset']}.");
        }

        $treeDepth = $this->computeTreeDepth($root);

        if ($treeDepth > $maxAstDepth) {
            throw new InvalidArgumentException("Formula exceeds maximum AST nesting depth ({$maxAstDepth}).");
        }

        return new SafeFormulaAst(
            root: $root,
            referencedColumns: array_keys($state->referencedColumns),
            functionsUsed: array_keys($state->functionsUsed),
            depth: $treeDepth,
            nodeCount: $state->nodeCount,
            expression: $expression,
        );
    }

    /**
     * @return array{compilable: bool, reason: string|null}
     */
    public function canCompileSql(
        SafeFormulaAst $ast,
        FormulaReferenceMetadata $referenceContext,
        FormulaBridgeConfig $bridgeConfig,
    ): array {
        if (! $bridgeConfig->allowSqlCompilation) {
            return [
                'compilable' => false,
                'reason' => 'SQL compilation is disabled for formula columns on this table.',
            ];
        }

        foreach ($ast->functionsUsed as $fnName) {
            $spec = self::FUNCTION_SPECS[$fnName] ?? null;

            if ($spec === null || ! $spec['sql_compilable']) {
                return [
                    'compilable' => false,
                    'reason' => "Function [{$fnName}] is evaluated in PHP and does not support SQL sorting.",
                ];
            }
        }

        foreach ($ast->referencedColumns as $colKey) {
            if (! $referenceContext->isSqlCompilable($colKey)) {
                return [
                    'compilable' => false,
                    'reason' => "Column [{$colKey}] does not support SQL compilation.",
                ];
            }
        }

        return [
            'compilable' => true,
            'reason' => null,
        ];
    }

    public function evaluate(
        SafeFormulaAst $ast,
        mixed $row,
        FormulaReferenceMetadata $referenceContext,
        string $timezone = 'UTC',
        int $maxStringLength = 4096,
    ): mixed {
        /** @var array<string, mixed> $rowValuesCache */
        $rowValuesCache = [];

        return $this->evalNode(
            node: $ast->root,
            row: $row,
            referenceContext: $referenceContext,
            rowValuesCache: $rowValuesCache,
            timezone: $timezone,
            maxStringLength: max(1, $maxStringLength),
        );
    }

    /**
     * @return list<array{type: string, value: mixed, offset: int}>
     */
    private function tokenize(string $expression): array
    {
        $len = strlen($expression);
        $i = 0;
        $tokens = [];

        while ($i < $len) {
            $ch = $expression[$i];

            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                $i++;

                continue;
            }

            if (ord($ch) < 0x20 || ord($ch) === 0x7F) {
                throw new InvalidArgumentException("Formula contains invalid control byte at offset {$i}.");
            }

            if ($ch === '-' && ($i + 1 < $len) && $expression[$i + 1] === '-') {
                throw new InvalidArgumentException("SQL comment syntax '--' is not allowed at offset {$i}.");
            }

            if ($ch === '/' && ($i + 1 < $len) && $expression[$i + 1] === '*') {
                throw new InvalidArgumentException("Comment syntax '/*' is not allowed at offset {$i}.");
            }

            if ($ch === '\'' || $ch === '"') {
                $quote = $ch;
                $start = $i;
                $i++;
                $buf = '';
                $closed = false;

                while ($i < $len) {
                    $c = $expression[$i];

                    if ($c === '\\') {
                        $i++;

                        if ($i >= $len) {
                            throw new InvalidArgumentException("Unterminated escape sequence in string at offset {$start}.");
                        }

                        $escaped = $expression[$i];
                        $buf .= match ($escaped) {
                            'n' => "\n",
                            'r' => "\r",
                            't' => "\t",
                            '\\', '\'', '"' => $escaped,
                            default => throw new InvalidArgumentException("Unsupported string escape '\\{$escaped}' at offset {$i}."),
                        };
                        $i++;

                        continue;
                    }

                    if ($c === $quote) {
                        $closed = true;
                        $i++;

                        break;
                    }

                    $buf .= $c;
                    $i++;
                }

                if (! $closed) {
                    throw new InvalidArgumentException("Unterminated string literal at offset {$start}.");
                }

                $tokens[] = ['type' => 'STRING', 'value' => $buf, 'offset' => $start];

                continue;
            }

            if ($ch === '[') {
                $start = $i;
                $end = strpos($expression, ']', $i + 1);

                if ($end === false) {
                    throw new InvalidArgumentException("Unterminated bracketed column reference at offset {$start}.");
                }

                $inner = substr($expression, $i + 1, $end - $i - 1);

                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $inner) !== 1) {
                    throw new InvalidArgumentException("Invalid bracketed column identifier [{$inner}] at offset {$start}.");
                }

                $tokens[] = ['type' => 'COL_REF', 'value' => $inner, 'offset' => $start];
                $i = $end + 1;

                continue;
            }

            if ($ch >= '0' && $ch <= '9') {
                $start = $i;

                while ($i < $len && $expression[$i] >= '0' && $expression[$i] <= '9') {
                    $i++;
                }

                $isFloat = false;

                if ($i < $len && $expression[$i] === '.') {
                    if ($i + 1 >= $len || $expression[$i + 1] < '0' || $expression[$i + 1] > '9') {
                        throw new InvalidArgumentException("Malformed numeric literal at offset {$start}.");
                    }

                    $isFloat = true;
                    $i++;

                    while ($i < $len && $expression[$i] >= '0' && $expression[$i] <= '9') {
                        $i++;
                    }
                }

                if ($i < $len && ($expression[$i] === '.' || $expression[$i] === '_' || ($expression[$i] >= 'A' && $expression[$i] <= 'Z') || ($expression[$i] >= 'a' && $expression[$i] <= 'z'))) {
                    throw new InvalidArgumentException("Invalid character after numeric literal at offset {$i}.");
                }

                $rawNum = substr($expression, $start, $i - $start);
                $numVal = $isFloat
                    ? (float) $rawNum
                    : (($intVal = filter_var($rawNum, FILTER_VALIDATE_INT)) !== false ? $intVal : (float) $rawNum);

                $tokens[] = ['type' => 'NUMBER', 'value' => $numVal, 'offset' => $start];

                continue;
            }

            if ($ch === '_' || ($ch >= 'A' && $ch <= 'Z') || ($ch >= 'a' && $ch <= 'z')) {
                $start = $i;

                while ($i < $len) {
                    $c = $expression[$i];

                    if ($c === '_' || ($c >= 'A' && $c <= 'Z') || ($c >= 'a' && $c <= 'z') || ($c >= '0' && $c <= '9')) {
                        $i++;

                        continue;
                    }

                    break;
                }

                $word = substr($expression, $start, $i - $start);
                $upper = strtoupper($word);

                $tokens[] = match ($upper) {
                    'TRUE' => ['type' => 'BOOL', 'value' => true, 'offset' => $start],
                    'FALSE' => ['type' => 'BOOL', 'value' => false, 'offset' => $start],
                    'NULL' => ['type' => 'NULL', 'value' => null, 'offset' => $start],
                    'AND' => ['type' => 'AND', 'value' => 'AND', 'offset' => $start],
                    'OR' => ['type' => 'OR', 'value' => 'OR', 'offset' => $start],
                    'NOT' => ['type' => 'NOT', 'value' => 'NOT', 'offset' => $start],
                    default => ['type' => 'IDENT', 'value' => $word, 'offset' => $start],
                };

                continue;
            }

            if ($ch === '?' && ($i + 1 < $len) && $expression[$i + 1] === '?') {
                $tokens[] = ['type' => 'NULL_COALESCE', 'value' => '??', 'offset' => $i];
                $i += 2;

                continue;
            }

            if ($ch === '!' && ($i + 1 < $len) && $expression[$i + 1] === '=') {
                $tokens[] = ['type' => 'NEQ', 'value' => '!=', 'offset' => $i];
                $i += 2;

                continue;
            }

            if ($ch === '<' && ($i + 1 < $len) && $expression[$i + 1] === '=') {
                $tokens[] = ['type' => 'LTE', 'value' => '<=', 'offset' => $i];
                $i += 2;

                continue;
            }

            if ($ch === '>' && ($i + 1 < $len) && $expression[$i + 1] === '=') {
                $tokens[] = ['type' => 'GTE', 'value' => '>=', 'offset' => $i];
                $i += 2;

                continue;
            }

            if ($ch === '=' && ($i + 1 < $len) && $expression[$i + 1] === '=') {
                throw new InvalidArgumentException("Operator '==' is not supported; use '=' at offset {$i}.");
            }

            if ($ch === '<' && ($i + 1 < $len) && $expression[$i + 1] === '>') {
                throw new InvalidArgumentException("Operator '<>' is not supported; use '!=' at offset {$i}.");
            }

            $singleType = match ($ch) {
                '=' => 'EQ',
                '<' => 'LT',
                '>' => 'GT',
                '+' => 'PLUS',
                '-' => 'MINUS',
                '*' => 'MUL',
                '/' => 'DIV',
                '%' => 'MOD',
                '(' => 'LPAREN',
                ')' => 'RPAREN',
                ',' => 'COMMA',
                default => null,
            };

            if ($singleType === null) {
                throw new InvalidArgumentException("Disallowed token '{$ch}' at offset {$i}.");
            }

            $tokens[] = ['type' => $singleType, 'value' => $ch, 'offset' => $i];
            $i++;
        }

        return $tokens;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseNullCoalesce(object $state, int $depth): array
    {
        $state->assertDepth($depth);
        $left = $this->parseLogicalOr($state, $depth);

        while ($state->peek()['type'] === 'NULL_COALESCE') {
            $state->advance();
            $state->bumpNodeCount();
            $right = $this->parseLogicalOr($state, $depth);
            $left = ['type' => 'binary', 'op' => '??', 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseLogicalOr(object $state, int $depth): array
    {
        $left = $this->parseLogicalAnd($state, $depth);

        while ($state->peek()['type'] === 'OR') {
            $state->advance();
            $state->bumpNodeCount();
            $right = $this->parseLogicalAnd($state, $depth);
            $left = ['type' => 'binary', 'op' => 'OR', 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseLogicalAnd(object $state, int $depth): array
    {
        $left = $this->parseEquality($state, $depth);

        while ($state->peek()['type'] === 'AND') {
            $state->advance();
            $state->bumpNodeCount();
            $right = $this->parseEquality($state, $depth);
            $left = ['type' => 'binary', 'op' => 'AND', 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseEquality(object $state, int $depth): array
    {
        $left = $this->parseComparison($state, $depth);

        while (in_array($state->peek()['type'], ['EQ', 'NEQ'], true)) {
            $tok = $state->advance();
            $state->bumpNodeCount();
            $right = $this->parseComparison($state, $depth);
            $left = ['type' => 'binary', 'op' => $tok['value'], 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseComparison(object $state, int $depth): array
    {
        $left = $this->parseAdditive($state, $depth);

        while (in_array($state->peek()['type'], ['LT', 'LTE', 'GT', 'GTE'], true)) {
            $tok = $state->advance();
            $state->bumpNodeCount();
            $right = $this->parseAdditive($state, $depth);
            $left = ['type' => 'binary', 'op' => $tok['value'], 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseAdditive(object $state, int $depth): array
    {
        $left = $this->parseMultiplicative($state, $depth);

        while (in_array($state->peek()['type'], ['PLUS', 'MINUS'], true)) {
            $tok = $state->advance();
            $state->bumpNodeCount();
            $right = $this->parseMultiplicative($state, $depth);
            $left = ['type' => 'binary', 'op' => $tok['value'], 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseMultiplicative(object $state, int $depth): array
    {
        $left = $this->parseUnary($state, $depth);

        while (in_array($state->peek()['type'], ['MUL', 'DIV', 'MOD'], true)) {
            $tok = $state->advance();
            $state->bumpNodeCount();
            $right = $this->parseUnary($state, $depth);
            $left = ['type' => 'binary', 'op' => $tok['value'], 'left' => $left, 'right' => $right];
        }

        return $left;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseUnary(object $state, int $depth): array
    {
        $state->assertDepth($depth);
        $tok = $state->peek();

        if (in_array($tok['type'], ['MINUS', 'NOT'], true)) {
            $state->advance();
            $state->bumpNodeCount();
            $operand = $this->parseUnary($state, $depth + 1);

            return ['type' => 'unary', 'op' => $tok['value'], 'operand' => $operand];
        }

        return $this->parsePrimary($state, $depth);
    }

    /**
     * @return array<string, mixed>
     */
    private function parsePrimary(object $state, int $depth): array
    {
        $state->assertDepth($depth);
        $tok = $state->peek();

        if (in_array($tok['type'], ['NUMBER', 'STRING', 'BOOL', 'NULL'], true)) {
            $state->advance();
            $state->bumpNodeCount();

            return ['type' => 'literal', 'value' => $tok['value']];
        }

        if ($tok['type'] === 'COL_REF') {
            $state->advance();
            $state->bumpNodeCount();
            $colName = (string) $tok['value'];
            $state->referencedColumns[$colName] = true;

            return ['type' => 'column', 'name' => $colName];
        }

        if ($tok['type'] === 'IDENT') {
            $state->advance();
            $ident = (string) $tok['value'];

            if ($state->peek()['type'] === 'LPAREN') {
                $fnName = strtoupper($ident);
                $spec = self::FUNCTION_SPECS[$fnName] ?? null;

                if ($spec === null) {
                    throw new InvalidArgumentException("Function [{$fnName}] is not allowed in formulas.");
                }

                $state->advance(); // consume '('
                $state->bumpNodeCount();
                $state->functionsUsed[$fnName] = true;

                $args = [];

                if ($state->peek()['type'] !== 'RPAREN') {
                    while (true) {
                        $args[] = $this->parseNullCoalesce($state, $depth + 1);

                        if ($state->peek()['type'] === 'COMMA') {
                            $state->advance();

                            continue;
                        }

                        break;
                    }
                }

                if ($state->peek()['type'] !== 'RPAREN') {
                    throw new InvalidArgumentException("Expected ')' after arguments to {$fnName}().");
                }

                $state->advance(); // consume ')'

                $argCount = count($args);

                if ($argCount < $spec['min_args'] || $argCount > $spec['max_args']) {
                    throw new InvalidArgumentException(
                        "Function [{$fnName}] expects between {$spec['min_args']} and {$spec['max_args']} arguments, {$argCount} given."
                    );
                }

                return ['type' => 'call', 'name' => $fnName, 'args' => $args];
            }

            $state->bumpNodeCount();
            $state->referencedColumns[$ident] = true;

            return ['type' => 'column', 'name' => $ident];
        }

        if ($tok['type'] === 'LPAREN') {
            $state->advance();
            $inner = $this->parseNullCoalesce($state, $depth + 1);

            if ($state->peek()['type'] !== 'RPAREN') {
                throw new InvalidArgumentException("Expected closing ')' in formula expression.");
            }

            $state->advance();

            return ['type' => 'paren', 'inner' => $inner];
        }

        $repr = is_scalar($tok['value']) ? (string) $tok['value'] : $tok['type'];

        throw new InvalidArgumentException("Unexpected token [{$repr}] at offset {$tok['offset']}.");
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function computeTreeDepth(array $node): int
    {
        return match ($node['type']) {
            'literal', 'column' => 1,
            'paren' => 1 + $this->computeTreeDepth($node['inner']),
            'unary' => 1 + $this->computeTreeDepth($node['operand']),
            'binary' => 1 + max($this->computeTreeDepth($node['left']), $this->computeTreeDepth($node['right'])),
            'call' => $node['args'] === []
                ? 1
                : 1 + max(array_map($this->computeTreeDepth(...), $node['args'])),
            default => 1,
        };
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rowValuesCache
     */
    private function evalNode(
        array $node,
        mixed $row,
        FormulaReferenceMetadata $referenceContext,
        array &$rowValuesCache,
        string $timezone,
        int $maxStringLength,
    ): mixed {
        return match ($node['type']) {
            'literal' => $node['value'],
            'paren' => $this->evalNode($node['inner'], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength),
            'column' => $this->extractColumnValue((string) $node['name'], $row, $referenceContext, $rowValuesCache),
            'unary' => $this->evalUnary($node, $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength),
            'binary' => $this->evalBinary($node, $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength),
            'call' => $this->evalCall($node, $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $rowValuesCache
     */
    private function extractColumnValue(
        string $key,
        mixed $row,
        FormulaReferenceMetadata $referenceContext,
        array &$rowValuesCache,
    ): mixed {
        if (array_key_exists($key, $rowValuesCache)) {
            return $rowValuesCache[$key];
        }

        $column = $referenceContext->column($key);

        if ($column === null) {
            return $rowValuesCache[$key] = null;
        }

        return $rowValuesCache[$key] = ScalarNormalizer::enumValue($column->extractValue($row));
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rowValuesCache
     */
    private function evalUnary(
        array $node,
        mixed $row,
        FormulaReferenceMetadata $referenceContext,
        array &$rowValuesCache,
        string $timezone,
        int $maxStringLength,
    ): mixed {
        $val = $this->evalNode($node['operand'], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);

        if ($node['op'] === 'NOT') {
            return ! (bool) $val;
        }

        if ($val === null || ! is_numeric($val)) {
            return null;
        }

        $neg = is_int($val) ? -$val : -(float) $val;

        if (is_float($neg) && ! is_finite($neg)) {
            return null;
        }

        return $neg;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rowValuesCache
     */
    private function evalBinary(
        array $node,
        mixed $row,
        FormulaReferenceMetadata $referenceContext,
        array &$rowValuesCache,
        string $timezone,
        int $maxStringLength,
    ): mixed {
        $op = (string) $node['op'];

        if ($op === '??') {
            $left = $this->evalNode($node['left'], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);

            return $left !== null
                ? $left
                : $this->evalNode($node['right'], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);
        }

        if ($op === 'OR') {
            $left = $this->evalNode($node['left'], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);

            if ((bool) $left) {
                return true;
            }

            return (bool) $this->evalNode($node['right'], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);
        }

        if ($op === 'AND') {
            $left = $this->evalNode($node['left'], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);

            if (! (bool) $left) {
                return false;
            }

            return (bool) $this->evalNode($node['right'], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);
        }

        $left = $this->evalNode($node['left'], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);
        $right = $this->evalNode($node['right'], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);

        if (in_array($op, ['=', '!=', '<', '<=', '>', '>='], true)) {
            return $this->evalComparison($op, $left, $right, $timezone);
        }

        if ($left === null || $right === null || ! is_numeric($left) || ! is_numeric($right)) {
            return null;
        }

        $leftNum = is_int($left) ? $left : (float) $left;
        $rightNum = is_int($right) ? $right : (float) $right;

        $result = match ($op) {
            '+' => $leftNum + $rightNum,
            '-' => $leftNum - $rightNum,
            '*' => $leftNum * $rightNum,
            '/' => ((float) $rightNum == 0.0) ? null : ($leftNum / $rightNum),
            '%' => $this->evalModulo($leftNum, $rightNum),
            default => null,
        };

        if (is_float($result) && ! is_finite($result)) {
            return null;
        }

        return $result;
    }

    private function evalModulo(int|float $left, int|float $right): int|float|null
    {
        if (is_int($left) && is_int($right)) {
            return $right === 0 ? null : ($left % $right);
        }

        if ((float) $right == 0.0) {
            return null;
        }

        $mod = fmod((float) $left, (float) $right);

        return is_finite($mod) ? $mod : null;
    }

    private function evalComparison(string $op, mixed $left, mixed $right, string $timezone): bool
    {
        if ($op === '=' || $op === '!=') {
            if ($left === null || $right === null) {
                $equal = $left === $right;

                return $op === '=' ? $equal : ! $equal;
            }

            if ($left instanceof DateTimeInterface && $right instanceof DateTimeInterface) {
                $equal = $left->getTimestamp() === $right->getTimestamp();

                return $op === '=' ? $equal : ! $equal;
            }

            if (is_numeric($left) && is_numeric($right)) {
                $equal = (float) $left == (float) $right;

                return $op === '=' ? $equal : ! $equal;
            }

            if (is_bool($left) || is_bool($right)) {
                $equal = (bool) $left === (bool) $right;

                return $op === '=' ? $equal : ! $equal;
            }

            $equal = ScalarNormalizer::toString($left) === ScalarNormalizer::toString($right);

            return $op === '=' ? $equal : ! $equal;
        }

        if ($left === null || $right === null) {
            return false;
        }

        if ($left instanceof DateTimeInterface || $right instanceof DateTimeInterface) {
            $leftDate = $this->parseDate($left, $timezone);
            $rightDate = $this->parseDate($right, $timezone);

            if ($leftDate === null || $rightDate === null) {
                return false;
            }

            $cmp = $leftDate->getTimestamp() <=> $rightDate->getTimestamp();
        } elseif (is_numeric($left) && is_numeric($right)) {
            $cmp = (float) $left <=> (float) $right;
        } else {
            $cmp = ScalarNormalizer::toString($left) <=> ScalarNormalizer::toString($right);
        }

        return match ($op) {
            '<' => $cmp < 0,
            '<=' => $cmp <= 0,
            '>' => $cmp > 0,
            '>=' => $cmp >= 0,
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $rowValuesCache
     */
    private function evalCall(
        array $node,
        mixed $row,
        FormulaReferenceMetadata $referenceContext,
        array &$rowValuesCache,
        string $timezone,
        int $maxStringLength,
    ): mixed {
        $name = (string) $node['name'];
        /** @var list<array<string, mixed>> $args */
        $args = $node['args'];

        if ($name === 'IF') {
            $cond = $this->evalNode($args[0], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);

            return (bool) $cond
                ? $this->evalNode($args[1], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength)
                : $this->evalNode($args[2], $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);
        }

        if ($name === 'COALESCE') {
            foreach ($args as $argNode) {
                $val = $this->evalNode($argNode, $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength);

                if ($val !== null) {
                    return $val;
                }
            }

            return null;
        }

        $values = array_map(
            fn (array $argNode): mixed => $this->evalNode($argNode, $row, $referenceContext, $rowValuesCache, $timezone, $maxStringLength),
            $args,
        );

        return match ($name) {
            'ROUND' => $this->fnRound($values[0], $values[1] ?? 0),
            'ABS' => $this->fnAbs($values[0]),
            'MIN' => $this->fnMinMax($values, findMax: false),
            'MAX' => $this->fnMinMax($values, findMax: true),
            'DAYS_BETWEEN' => $this->fnDaysBetween($values[0], $values[1], $timezone),
            'CONCAT' => $this->fnConcat($values, $maxStringLength),
            'LOWER' => $this->fnCase($values[0], upper: false, maxStringLength: $maxStringLength),
            'UPPER' => $this->fnCase($values[0], upper: true, maxStringLength: $maxStringLength),
            default => null,
        };
    }

    private function fnRound(mixed $num, mixed $decimals): ?float
    {
        if (! is_numeric($num) || ! is_numeric($decimals)) {
            return null;
        }

        $precision = max(0, min(6, (int) $decimals));
        $rounded = round((float) $num, $precision);

        if (! is_finite($rounded)) {
            return null;
        }

        return $rounded == 0.0 ? 0.0 : $rounded;
    }

    private function fnAbs(mixed $num): int|float|null
    {
        if (! is_numeric($num)) {
            return null;
        }

        $res = is_int($num) ? abs($num) : abs((float) $num);

        if (is_float($res) && ! is_finite($res)) {
            return null;
        }

        return $res;
    }

    /**
     * @param  list<mixed>  $values
     */
    private function fnMinMax(array $values, bool $findMax): mixed
    {
        $nonNull = array_values(array_filter($values, static fn (mixed $v): bool => $v !== null));

        if ($nonNull === []) {
            return null;
        }

        $allNumeric = true;

        foreach ($nonNull as $item) {
            if (! is_numeric($item)) {
                $allNumeric = false;

                break;
            }
        }

        $best = $nonNull[0];

        foreach (array_slice($nonNull, 1) as $candidate) {
            $cmp = $allNumeric
                ? ((float) $candidate <=> (float) $best)
                : (ScalarNormalizer::toString($candidate) <=> ScalarNormalizer::toString($best));

            if ($findMax ? ($cmp > 0) : ($cmp < 0)) {
                $best = $candidate;
            }
        }

        return $best;
    }

    private function fnDaysBetween(mixed $start, mixed $end, string $timezone): int|float|null
    {
        $dateA = $this->parseDate($start, $timezone);
        $dateB = $this->parseDate($end, $timezone);

        if ($dateA === null || $dateB === null) {
            return null;
        }

        $diffSeconds = $dateB->getTimestamp() - $dateA->getTimestamp();

        if ($diffSeconds % 86400 === 0) {
            return intdiv($diffSeconds, 86400);
        }

        return $diffSeconds / 86400.0;
    }

    /**
     * @param  list<mixed>  $values
     */
    private function fnConcat(array $values, int $maxStringLength): string
    {
        $out = '';

        foreach ($values as $value) {
            if ($value === null) {
                continue;
            }

            if ($value instanceof DateTimeInterface) {
                $part = CarbonImmutable::instance($value)->utc()->toIso8601String();
            } elseif (is_bool($value)) {
                $part = $value ? 'true' : 'false';
            } else {
                $part = ScalarNormalizer::toString($value);
            }

            $out .= $part;

            if (mb_strlen($out, 'UTF-8') >= $maxStringLength) {
                return mb_substr($out, 0, $maxStringLength, 'UTF-8');
            }
        }

        return $out;
    }

    private function fnCase(mixed $value, bool $upper, int $maxStringLength): ?string
    {
        if ($value === null) {
            return null;
        }

        $str = ScalarNormalizer::toNullableString($value);

        if ($str === null) {
            return null;
        }

        $converted = $upper ? mb_strtoupper($str, 'UTF-8') : mb_strtolower($str, 'UTF-8');

        return mb_substr($converted, 0, $maxStringLength, 'UTF-8');
    }

    private function parseDate(mixed $value, string $timezone): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '' || is_numeric($trimmed)) {
            return null;
        }

        try {
            return CarbonImmutable::parse($trimmed, $timezone);
        } catch (Throwable) {
            return null;
        }
    }
}
