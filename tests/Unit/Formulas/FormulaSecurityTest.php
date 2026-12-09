<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Formulas;

use PHPUnit\Framework\TestCase;
use Tabula\Columns\NumberColumn;
use Tabula\Exceptions\FormulaSecurityException;
use Tabula\Exceptions\FormulaSyntaxException;
use Tabula\Formulas\FormulaEvaluator;
use Tabula\Formulas\FormulaParser;
use Tabula\Formulas\FormulaReferenceContext;

final class FormulaSecurityTest extends TestCase
{
    public function test_rejects_code_injection_reflection_and_sql_injection_payloads(): void
    {
        $parser = new FormulaParser;

        $maliciousPayloads = [
            "system('id')",
            'phpinfo()',
            "\${exec('ls')}",
            "eval('1+1')",
            'user.password',
            'constructor()',
            '__proto__',
            '[__proto__]',
            '`ls -la`',
            '1; DROP TABLE users',
            '1 -- comment',
            '1 /* comment */',
            'UNION SELECT * FROM users',
            'amount + ',
            '',
            '"unterminated',
            '123abc',
            'revenue..cost',
        ];

        foreach ($maliciousPayloads as $payload) {
            try {
                $parser->parse($payload);
                $this->fail("Expected FormulaSyntaxException for payload [{$payload}].");
            } catch (FormulaSyntaxException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_enforces_expression_length_ast_depth_and_node_caps(): void
    {
        $parser = new FormulaParser(maxExpressionLength: 1024, maxAstDepth: 12, maxAstNodes: 64);

        // 1. Expression > 1024 characters
        try {
            $parser->parse(str_repeat('1+', 600).'1');
            $this->fail('Expected expression length limit rejection.');
        } catch (FormulaSyntaxException $e) {
            $this->assertSame('expression_too_long', $e->diagnosticCode);
        }

        // 2. 12 nested parens passes, 13 nested parens rejected
        $validParens = str_repeat('(', 12).'1'.str_repeat(')', 12);
        $this->assertSame(12, $parser->parse($validParens)->depth);

        try {
            $parser->parse(str_repeat('(', 13).'1'.str_repeat(')', 13));
            $this->fail('Expected AST depth limit rejection.');
        } catch (FormulaSyntaxException $e) {
            $this->assertSame('ast_depth_exceeded', $e->diagnosticCode);
        }

        // 3. Wide expression (> 64 AST nodes)
        try {
            $parser->parse(implode('+', array_fill(0, 40, '1'))); // 40 literals + 39 operators = 79 nodes
            $this->fail('Expected AST node limit rejection.');
        } catch (FormulaSyntaxException $e) {
            $this->assertSame('ast_node_limit_exceeded', $e->diagnosticCode);
        }
    }

    public function test_concat_amplification_is_safely_bounded_without_memory_spike(): void
    {
        $parser = new FormulaParser;
        $evaluator = new FormulaEvaluator(maxStringLength: 128);
        $ctx = new FormulaReferenceContext(
            allowedColumns: ['chunk' => NumberColumn::make('chunk', 'Chunk')],
            columnMetadata: [['key' => 'chunk', 'label' => 'Chunk', 'value_type' => 'text', 'sql_compilable' => false]],
            metadataByKey: ['chunk' => ['key' => 'chunk', 'label' => 'Chunk', 'value_type' => 'text', 'sql_compilable' => false]],
        );

        $ast = $parser->parse('CONCAT(CONCAT(chunk, chunk, chunk, chunk), CONCAT(chunk, chunk, chunk, chunk))');
        $result = $evaluator->evaluate($ast, ['chunk' => str_repeat('A', 64)], $ctx);

        $this->assertIsString($result);
        $this->assertSame(128, strlen($result));
    }

    public function test_evaluator_blocks_unallowlisted_column_references_fail_closed(): void
    {
        $parser = new FormulaParser;
        $evaluator = new FormulaEvaluator;

        $ast = $parser->parse("CONCAT(ssn, '')");
        $ctx = FormulaReferenceContext::empty();

        $this->expectException(FormulaSecurityException::class);
        $this->expectExceptionMessage('Column [ssn] cannot be referenced in formulas.');

        $evaluator->evaluate($ast, ['ssn' => '123-45-6789'], $ctx);
    }
}
