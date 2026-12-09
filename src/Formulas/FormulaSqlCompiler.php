<?php

declare(strict_types=1);

namespace Tabula\Formulas;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tabula\Exceptions\FormulaSecurityException;
use Tabula\Formulas\Ast\BinaryOpNode;
use Tabula\Formulas\Ast\ColumnRefNode;
use Tabula\Formulas\Ast\FormulaNode;
use Tabula\Formulas\Ast\FunctionCallNode;
use Tabula\Formulas\Ast\LiteralNode;
use Tabula\Formulas\Ast\NullCoalesceNode;
use Tabula\Formulas\Ast\UnaryOpNode;
use Tabula\Query\SqlSummaryCompiler;
use Tabula\Support\JsonPathSql;

/**
 * Opt-in driver-portable SQL compiler for validated formula ASTs with strictly bound parameters.
 */
final class FormulaSqlCompiler
{
    private const array SUPPORTED_DRIVERS = ['sqlite', 'pgsql', 'mysql', 'mariadb'];

    private const int MAX_COMPILED_SQL_LENGTH = 8192;

    private const int MAX_COMPILED_BINDINGS = 128;

    public function __construct(
        private readonly bool $allowConcatInSql = false,
    ) {}

    public function canCompile(FormulaAst $ast, FormulaReferenceContext $context, string $driver): bool
    {
        return $this->nonCompilableReason($ast, $context, $driver) === null;
    }

    public function nonCompilableReason(FormulaAst $ast, FormulaReferenceContext $context, string $driver): ?string
    {
        if (! in_array($driver, self::SUPPORTED_DRIVERS, true)) {
            return "Database driver [{$driver}] does not support SQL formula compilation.";
        }

        $nodeReason = $this->checkNodeCompilable($ast->root, $context, $driver);

        if ($nodeReason !== null) {
            return $nodeReason;
        }

        if (substr_count($ast->expression, '(') > 16) {
            return 'Expression complexity exceeds SQL compiler limits.';
        }

        $estimate = $this->estimateCompiledComplexity($ast->root, $context, $driver);

        if ($estimate['sql'] > self::MAX_COMPILED_SQL_LENGTH || $estimate['bindings'] > self::MAX_COMPILED_BINDINGS) {
            return 'Compiled SQL formula exceeds safety length or binding bounds.';
        }

        return null;
    }

    /**
     * Compile a validated formula AST into SQL text and strictly bound parameter bindings.
     *
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     */
    public function compile(
        FormulaAst $ast,
        FormulaReferenceContext $context,
        EloquentBuilder|QueryBuilder $query,
    ): CompiledSqlFormula {
        $driver = $query->getConnection()->getDriverName();
        $reason = $this->nonCompilableReason($ast, $context, $driver);

        if ($reason !== null) {
            throw new FormulaSecurityException(
                message: $reason,
                diagnosticCode: 'non_sql_compilable',
            );
        }

        $bindings = [];
        $sql = $this->compileNode($ast->root, $context, $query, $driver, $bindings);

        if (strlen($sql) > self::MAX_COMPILED_SQL_LENGTH || count($bindings) > self::MAX_COMPILED_BINDINGS) {
            throw new FormulaSecurityException(
                message: 'Compiled SQL formula exceeds safety length or binding bounds.',
                diagnosticCode: 'non_sql_compilable',
            );
        }

        return new CompiledSqlFormula($sql, $bindings);
    }

    private function checkNodeCompilable(FormulaNode $node, FormulaReferenceContext $context, string $driver): ?string
    {
        if ($node instanceof LiteralNode) {
            return null;
        }

        if ($node instanceof ColumnRefNode) {
            if (! $context->allowsColumn($node->columnKey)) {
                return "Column [{$node->columnKey}] cannot be referenced in formulas.";
            }

            if (! $context->isSqlCompilable($node->columnKey)) {
                return "Column [{$node->columnKey}] is not SQL-compilable (EAV, closure, or relation path).";
            }

            return null;
        }

        if ($node instanceof UnaryOpNode) {
            return $this->checkNodeCompilable($node->operand, $context, $driver);
        }

        if ($node instanceof NullCoalesceNode) {
            return $this->checkNodeCompilable($node->left, $context, $driver)
                ?? $this->checkNodeCompilable($node->right, $context, $driver);
        }

        if ($node instanceof BinaryOpNode) {
            return $this->checkNodeCompilable($node->left, $context, $driver)
                ?? $this->checkNodeCompilable($node->right, $context, $driver);
        }

        if ($node instanceof FunctionCallNode) {
            if ($node->name === 'CONCAT' && ! $this->allowConcatInSql) {
                return 'Function [CONCAT] runs via PHP evaluator only.';
            }

            if (($node->name === 'MIN' || $node->name === 'MAX') && $driver !== 'pgsql') {
                if (count($node->arguments) > 4) {
                    return 'Multi-argument MIN/MAX (>4 arguments) runs via PHP evaluator only on non-PostgreSQL drivers.';
                }

                foreach ($node->arguments as $arg) {
                    if ($this->containsNestedFunction($arg, ['MIN', 'MAX'])) {
                        return 'Nested MIN/MAX runs via PHP evaluator only on non-PostgreSQL drivers.';
                    }
                }
            }

            foreach ($node->arguments as $arg) {
                $err = $this->checkNodeCompilable($arg, $context, $driver);

                if ($err !== null) {
                    return $err;
                }
            }

            return null;
        }

        return 'Unsupported AST node.';
    }

    /**
     * Estimate upper-bound SQL byte length and exact parameter binding count before SQL compilation.
     *
     * @return array{sql: int, bindings: int}
     */
    private function estimateCompiledComplexity(
        FormulaNode $node,
        FormulaReferenceContext $context,
        string $driver,
    ): array {
        if ($node instanceof LiteralNode) {
            if ($node->valueType === 'null') {
                return ['sql' => 4, 'bindings' => 0];
            }

            if ($node->valueType === 'boolean') {
                return ['sql' => $driver === 'pgsql' ? 19 : 1, 'bindings' => 1];
            }

            if ($node->valueType === 'number') {
                return ['sql' => $driver === 'pgsql' ? 18 : 1, 'bindings' => 1];
            }

            return ['sql' => 1, 'bindings' => 1];
        }

        if ($node instanceof ColumnRefNode) {
            $column = $context->column($node->columnKey);

            if ($column === null) {
                return ['sql' => 64, 'bindings' => 0];
            }

            if ($column->hasJsonPath()) {
                $cast = match ($context->valueType($node->columnKey)) {
                    'number', 'money' => 'numeric',
                    'boolean' => 'boolean',
                    default => null,
                };
                $sampleSql = JsonPathSql::compileForDriver($driver, '"tabula_tbl"."tabula_col"', (string) $column->getJsonPath(), $cast);

                return ['sql' => strlen($sampleSql) + 64, 'bindings' => 0];
            }

            return ['sql' => strlen($column->getAttribute()) + 64, 'bindings' => 0];
        }

        if ($node instanceof UnaryOpNode) {
            $child = $this->estimateCompiledComplexity($node->operand, $context, $driver);

            return ['sql' => $child['sql'] + 8, 'bindings' => $child['bindings']];
        }

        if ($node instanceof NullCoalesceNode) {
            $left = $this->estimateCompiledComplexity($node->left, $context, $driver);
            $right = $this->estimateCompiledComplexity($node->right, $context, $driver);

            return ['sql' => 12 + $left['sql'] + $right['sql'], 'bindings' => $left['bindings'] + $right['bindings']];
        }

        if ($node instanceof BinaryOpNode) {
            if (($node->operator === '=' || $node->operator === '!=') && $node->right instanceof LiteralNode && $node->right->valueType === 'null') {
                $left = $this->estimateCompiledComplexity($node->left, $context, $driver);

                return ['sql' => 15 + $left['sql'], 'bindings' => $left['bindings']];
            }

            if (($node->operator === '=' || $node->operator === '!=') && $node->left instanceof LiteralNode && $node->left->valueType === 'null') {
                $right = $this->estimateCompiledComplexity($node->right, $context, $driver);

                return ['sql' => 15 + $right['sql'], 'bindings' => $right['bindings']];
            }

            $left = $this->estimateCompiledComplexity($node->left, $context, $driver);
            $right = $this->estimateCompiledComplexity($node->right, $context, $driver);
            $overhead = in_array($node->operator, ['/', '%'], true) ? 64 : 10;

            return ['sql' => $overhead + $left['sql'] + $right['sql'], 'bindings' => $left['bindings'] + $right['bindings']];
        }

        if ($node instanceof FunctionCallNode) {
            $argEstimates = array_map(
                fn (FormulaNode $arg): array => $this->estimateCompiledComplexity($arg, $context, $driver),
                $node->arguments,
            );

            if ($node->name === 'MIN' || $node->name === 'MAX') {
                if ($driver === 'pgsql') {
                    $sql = 12 + (count($argEstimates) * 2);
                    $bindings = 0;

                    foreach ($argEstimates as $est) {
                        $sql += $est['sql'];
                        $bindings += $est['bindings'];
                    }

                    return ['sql' => $sql, 'bindings' => $bindings];
                }

                $acc = array_shift($argEstimates) ?? ['sql' => 0, 'bindings' => 0];

                foreach ($argEstimates as $next) {
                    $acc = [
                        'sql' => 36 + (2 * $acc['sql']) + (2 * $next['sql']),
                        'bindings' => (2 * $acc['bindings']) + (2 * $next['bindings']),
                    ];
                }

                return $acc;
            }

            $sql = match ($node->name) {
                'IF' => 28,
                'DAYS_BETWEEN' => 64,
                'ROUND' => 48,
                default => 16 + (count($argEstimates) * 32),
            };
            $bindings = 0;

            foreach ($argEstimates as $est) {
                $sql += $est['sql'];
                $bindings += $est['bindings'];
            }

            return ['sql' => $sql, 'bindings' => $bindings];
        }

        return ['sql' => 64, 'bindings' => 0];
    }

    /**
     * @param  list<string>  $names
     */
    private function containsNestedFunction(FormulaNode $node, array $names): bool
    {
        if ($node instanceof FunctionCallNode) {
            if (in_array($node->name, $names, true)) {
                return true;
            }

            foreach ($node->arguments as $arg) {
                if ($this->containsNestedFunction($arg, $names)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof UnaryOpNode) {
            return $this->containsNestedFunction($node->operand, $names);
        }

        if ($node instanceof NullCoalesceNode) {
            return $this->containsNestedFunction($node->left, $names)
                || $this->containsNestedFunction($node->right, $names);
        }

        if ($node instanceof BinaryOpNode) {
            return $this->containsNestedFunction($node->left, $names)
                || $this->containsNestedFunction($node->right, $names);
        }

        return false;
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<mixed>  $bindings
     */
    private function compileNode(
        FormulaNode $node,
        FormulaReferenceContext $context,
        EloquentBuilder|QueryBuilder $query,
        string $driver,
        array &$bindings,
    ): string {
        if ($node instanceof LiteralNode) {
            if ($node->valueType === 'null') {
                return 'NULL';
            }

            if ($node->valueType === 'boolean') {
                if ($driver === 'pgsql') {
                    $bindings[] = (bool) $node->value;

                    return 'CAST(? AS boolean)';
                }

                $bindings[] = $node->value ? 1 : 0;

                return '?';
            }

            if ($node->valueType === 'number' && $driver === 'pgsql') {
                $bindings[] = $node->value;

                return 'CAST(? AS numeric)';
            }

            $bindings[] = $node->value;

            return '?';
        }

        if ($node instanceof ColumnRefNode) {
            $column = $context->column($node->columnKey);

            if ($column === null) {
                throw FormulaSecurityException::disallowedColumn($node->columnKey, $node->offset, $node->length);
            }

            if ($column->hasJsonPath()) {
                $cast = match ($context->valueType($node->columnKey)) {
                    'number', 'money' => 'numeric',
                    'boolean' => 'boolean',
                    default => null,
                };

                return JsonPathSql::extract($query, (string) $column->getJsonPath(), $cast);
            }

            return SqlSummaryCompiler::wrapColumn($query, $column->getAttribute());
        }

        if ($node instanceof UnaryOpNode) {
            $operand = $this->compileNode($node->operand, $context, $query, $driver, $bindings);

            return match ($node->operator) {
                '-' => "(-({$operand}))",
                'NOT' => "(NOT ({$operand}))",
                default => "({$operand})",
            };
        }

        if ($node instanceof NullCoalesceNode) {
            $left = $this->compileNode($node->left, $context, $query, $driver, $bindings);
            $right = $this->compileNode($node->right, $context, $query, $driver, $bindings);

            return "COALESCE({$left}, {$right})";
        }

        if ($node instanceof BinaryOpNode) {
            return $this->compileBinary($node, $context, $query, $driver, $bindings);
        }

        if ($node instanceof FunctionCallNode) {
            return $this->compileFunction($node, $context, $query, $driver, $bindings);
        }

        throw new FormulaSecurityException('Unsupported AST node for SQL compilation.', diagnosticCode: 'non_sql_compilable');
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<mixed>  $bindings
     */
    private function compileBinary(
        BinaryOpNode $node,
        FormulaReferenceContext $context,
        EloquentBuilder|QueryBuilder $query,
        string $driver,
        array &$bindings,
    ): string {
        if (($node->operator === '=' || $node->operator === '!=') && $node->right instanceof LiteralNode && $node->right->valueType === 'null') {
            $left = $this->compileNode($node->left, $context, $query, $driver, $bindings);

            return $node->operator === '=' ? "(({$left}) IS NULL)" : "(({$left}) IS NOT NULL)";
        }

        if (($node->operator === '=' || $node->operator === '!=') && $node->left instanceof LiteralNode && $node->left->valueType === 'null') {
            $right = $this->compileNode($node->right, $context, $query, $driver, $bindings);

            return $node->operator === '=' ? "(({$right}) IS NULL)" : "(({$right}) IS NOT NULL)";
        }

        if ($node->operator === '/') {
            $leftBindings = [];
            $rightBindings = [];
            $left = $this->compileNode($node->left, $context, $query, $driver, $leftBindings);
            $right = $this->compileNode($node->right, $context, $query, $driver, $rightBindings);

            array_push($bindings, ...$leftBindings, ...$rightBindings);

            return "((({$left}) * 1.0) / NULLIF(({$right}), 0))";
        }

        if ($node->operator === '%') {
            $left = $this->compileNode($node->left, $context, $query, $driver, $bindings);
            $right = $this->compileNode($node->right, $context, $query, $driver, $bindings);

            return match ($driver) {
                'pgsql' => "(({$left})::bigint % NULLIF(({$right})::bigint, 0))",
                'mysql', 'mariadb' => "MOD(CAST(({$left}) AS SIGNED), NULLIF(CAST(({$right}) AS SIGNED), 0))",
                default => "(CAST(({$left}) AS INTEGER) % NULLIF(CAST(({$right}) AS INTEGER), 0))",
            };
        }

        $left = $this->compileNode($node->left, $context, $query, $driver, $bindings);
        $right = $this->compileNode($node->right, $context, $query, $driver, $bindings);

        $sqlOp = $node->operator === '!=' ? '<>' : $node->operator;

        return "(({$left}) {$sqlOp} ({$right}))";
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<mixed>  $bindings
     */
    private function compileFunction(
        FunctionCallNode $node,
        FormulaReferenceContext $context,
        EloquentBuilder|QueryBuilder $query,
        string $driver,
        array &$bindings,
    ): string {
        if ($node->name === 'DAYS_BETWEEN') {
            $b = $this->compileNode($node->arguments[1], $context, $query, $driver, $bindings);
            $a = $this->compileNode($node->arguments[0], $context, $query, $driver, $bindings);

            return match ($driver) {
                'pgsql' => "(EXTRACT(EPOCH FROM (({$b})::timestamp - ({$a})::timestamp)) / 86400.0)",
                'mysql', 'mariadb' => "DATEDIFF({$b}, {$a})",
                default => "(julianday({$b}) - julianday({$a}))",
            };
        }

        if ($node->name === 'IF') {
            $cond = $this->compileNode($node->arguments[0], $context, $query, $driver, $bindings);
            $thenVal = $this->compileNode($node->arguments[1], $context, $query, $driver, $bindings);
            $elseVal = $this->compileNode($node->arguments[2], $context, $query, $driver, $bindings);

            return "(CASE WHEN ({$cond}) THEN ({$thenVal}) ELSE ({$elseVal}) END)";
        }

        if ($node->name === 'ROUND') {
            $val = $this->compileNode($node->arguments[0], $context, $query, $driver, $bindings);
            $decimals = isset($node->arguments[1])
                ? $this->compileNode($node->arguments[1], $context, $query, $driver, $bindings)
                : '0';

            if ($driver === 'pgsql') {
                return "ROUND(({$val})::numeric, CAST(({$decimals}) AS integer))";
            }

            return "ROUND(({$val}), {$decimals})";
        }

        if ($node->name === 'MIN' || $node->name === 'MAX') {
            return $this->compileMinMax($node, $context, $query, $driver, $bindings);
        }

        $compiledArgs = [];

        foreach ($node->arguments as $arg) {
            $compiledArgs[] = $this->compileNode($arg, $context, $query, $driver, $bindings);
        }

        return match ($node->name) {
            'COALESCE' => 'COALESCE('.implode(', ', $compiledArgs).')',
            'ABS' => "ABS({$compiledArgs[0]})",
            'LOWER' => "LOWER({$compiledArgs[0]})",
            'UPPER' => "UPPER({$compiledArgs[0]})",
            'CONCAT' => $this->compileConcat($compiledArgs, $driver),
            default => throw new FormulaSecurityException("Function [{$node->name}] cannot be compiled to SQL.", diagnosticCode: 'non_sql_compilable'),
        };
    }

    /**
     * @param  EloquentBuilder<Model>|QueryBuilder  $query
     * @param  list<mixed>  $bindings
     */
    private function compileMinMax(
        FunctionCallNode $node,
        FormulaReferenceContext $context,
        EloquentBuilder|QueryBuilder $query,
        string $driver,
        array &$bindings,
    ): string {
        $isMin = $node->name === 'MIN';

        if ($driver === 'pgsql') {
            $compiled = [];

            foreach ($node->arguments as $arg) {
                $compiled[] = $this->compileNode($arg, $context, $query, $driver, $bindings);
            }

            $fn = $isMin ? 'LEAST' : 'GREATEST';

            return "{$fn}(".implode(', ', $compiled).')';
        }

        $sqlFn = $driver === 'sqlite'
            ? ($isMin ? 'MIN' : 'MAX')
            : ($isMin ? 'LEAST' : 'GREATEST');

        $parts = [];

        foreach ($node->arguments as $arg) {
            $partBindings = [];
            $partSql = $this->compileNode($arg, $context, $query, $driver, $partBindings);
            $parts[] = ['sql' => $partSql, 'bindings' => $partBindings];
        }

        $acc = array_shift($parts);

        foreach ($parts as $next) {
            $acc = [
                'sql' => "{$sqlFn}(COALESCE({$acc['sql']}, {$next['sql']}), COALESCE({$next['sql']}, {$acc['sql']}))",
                'bindings' => [...$acc['bindings'], ...$next['bindings'], ...$next['bindings'], ...$acc['bindings']],
            ];
        }

        array_push($bindings, ...$acc['bindings']);

        return $acc['sql'];
    }

    /**
     * @param  list<string>  $compiledArgs
     */
    private function compileConcat(array $compiledArgs, string $driver): string
    {
        $parts = array_map(
            static fn (string $sql): string => match ($driver) {
                'pgsql' => "COALESCE(CAST(({$sql}) AS TEXT), '')",
                'sqlite' => "COALESCE(CAST(({$sql}) AS TEXT), '')",
                default => "COALESCE(CAST(({$sql}) AS CHAR), '')",
            },
            $compiledArgs,
        );

        if ($driver === 'sqlite') {
            return '('.implode(' || ', $parts).')';
        }

        return 'CONCAT('.implode(', ', $parts).')';
    }
}
