<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit;

use Tabula\Enums\ImportTransformType;
use Tabula\Exceptions\InvalidImportTransformException;
use Tabula\Imports\Transforms\ImportTransform;
use Tabula\Imports\Transforms\ImportTransformPipeline;
use Tabula\Imports\Transforms\ImportTransformValidator;
use Tabula\Tests\TestCase;

final class ImportTransformPipelineTest extends TestCase
{
    public function test_applies_all_eleven_deterministic_transforms(): void
    {
        $pipeline = new ImportTransformPipeline;

        $this->assertSame('hello world', $pipeline->apply(" \u{00A0}hello world\u{FEFF}\n", [
            ImportTransform::trim(),
        ]));
        $this->assertSame('hello', $pipeline->apply('hello___', [
            ImportTransform::trim('_'),
        ]));
        $this->assertSame('abc-123', $pipeline->apply('ABC-123', [ImportTransform::lowercase()]));
        $this->assertSame('ABC-123', $pipeline->apply('abc-123', [ImportTransform::uppercase()]));
        $this->assertSame('Jane Doe', $pipeline->apply('jane DOE', [ImportTransform::titlecase()]));

        $this->assertSame('INV9001', $pipeline->apply('INV-9001 ', [
            ImportTransform::regexReplace('/[^A-Za-z0-9]/', ''),
        ]));

        $this->assertSame('USD', $pipeline->apply(" \t ", [
            ImportTransform::defaultIfEmpty('USD'),
        ]));
        $this->assertSame('EUR', $pipeline->apply('EUR', [
            ImportTransform::defaultIfEmpty('USD'),
        ]));

        $this->assertSame(-1234.56, $pipeline->apply('(€ 1.234,56)', [
            ImportTransform::parseNumber(decimalSeparator: ',', thousandsSeparator: '.', negativeParentheses: true),
        ]));
        $this->assertSame(1000, $pipeline->apply('$1,000', [
            ImportTransform::parseNumber(decimalSeparator: '.', thousandsSeparator: ','),
        ]));

        $this->assertTrue($pipeline->apply('YES', [ImportTransform::parseBoolean()]));
        $this->assertFalse($pipeline->apply('no', [ImportTransform::parseBoolean()]));

        $this->assertSame('2026-12-31', $pipeline->apply('31/12/2026', [
            ImportTransform::formatDate(fromFormat: 'd/m/Y', toFormat: 'Y-m-d'),
        ]));

        $this->assertSame('settled', $pipeline->apply('paid_ok', [
            ImportTransform::mapValues(['PAID_OK' => 'settled', 'FAIL' => 'failed']),
        ]));

        $this->assertSame(['vip', 'wholesale'], $pipeline->apply(' vip ; wholesale ; vip ', [
            ImportTransform::splitDelimiter(';', unique: true),
        ]));
    }

    public function test_chains_transforms_in_order_and_maps_lists(): void
    {
        $pipeline = new ImportTransformPipeline;

        $result = $pipeline->apply('  SEPA; eu; sePa  ', [
            ImportTransform::splitDelimiter(';'),
            ImportTransform::trim(),
            ImportTransform::uppercase(),
        ]);

        $this->assertSame(['SEPA', 'EU', 'SEPA'], $result);
    }

    public function test_rejects_rollover_dates_invalid_numbers_booleans_and_unmapped_values(): void
    {
        $pipeline = new ImportTransformPipeline;

        $rowOutcome = $pipeline->applyRow(
            [
                'posted_at' => '31/02/2026',
                'amount' => '12,34,56',
                'active' => 'maybe',
                'status' => 'UNKNOWN_CODE',
            ],
            [
                'posted_at' => [ImportTransform::formatDate('d/m/Y', 'Y-m-d')],
                'amount' => [ImportTransform::parseNumber(',', '.')],
                'active' => [ImportTransform::parseBoolean()],
                'status' => [ImportTransform::mapValues(['OK' => 'settled'], fallback: 'error')],
            ],
        );

        $this->assertArrayHasKey('posted_at', $rowOutcome['errors']);
        $this->assertArrayHasKey('amount', $rowOutcome['errors']);
        $this->assertArrayHasKey('active', $rowOutcome['errors']);
        $this->assertArrayHasKey('status', $rowOutcome['errors']);
    }

    public function test_validator_enforces_regex_prototype_and_structural_limits(): void
    {
        $validator = new ImportTransformValidator;

        $validated = $validator->validate([
            'amount' => [
                ['type' => 'trim'],
                ['type' => 'parse_number', 'params' => ['decimal_separator' => ',', 'thousands_separator' => '.']],
            ],
            'status' => [
                ['type' => 'map_values', 'params' => ['map' => "ok=settled\npending=open", 'fallback' => 'keep']],
            ],
        ], ['amount', 'status']);

        $this->assertSame([
            'ok' => 'settled',
            'pending' => 'open',
        ], $validated['status'][0]['params']['map']);

        try {
            $validator->validate([
                'code' => [
                    ['type' => 'regex_replace', 'params' => ['pattern' => '/[unclosed']],
                ],
            ], ['code']);
            $this->fail('Expected InvalidImportTransformException for malformed regex.');
        } catch (InvalidImportTransformException $e) {
            $this->assertStringContainsString('pattern', $e->getMessage());
        }

        try {
            $validator->validate([
                'code' => [
                    ['type' => 'regex_replace', 'params' => ['pattern' => '/'.str_repeat('a', 520).'/']],
                ],
            ], ['code']);
            $this->fail('Expected InvalidImportTransformException for oversized regex pattern.');
        } catch (InvalidImportTransformException $e) {
            $this->assertStringContainsString('512', $e->getMessage());
        }

        try {
            $validator->validate([
                'code' => [
                    ['type' => 'map_values', 'params' => ['map' => ['__proto__' => 'bad']]],
                ],
            ], ['code']);
            $this->fail('Expected InvalidImportTransformException for prototype key.');
        } catch (InvalidImportTransformException $e) {
            $this->assertSame(ImportTransformType::MapValues->value, $e->transformType);
        }

        try {
            $validator->validate([
                'code' => array_fill(0, 6, ['type' => 'trim']),
            ], ['code']);
            $this->fail('Expected InvalidImportTransformException when per-column count exceeds 5.');
        } catch (InvalidImportTransformException $e) {
            $this->assertStringContainsString('5', $e->getMessage());
        }

        try {
            $validator->validate([
                'secret_col' => [['type' => 'trim']],
            ], ['code']);
            $this->fail('Expected InvalidImportTransformException for unknown column key.');
        } catch (InvalidImportTransformException $e) {
            $this->assertSame('secret_col', $e->columnKey);
        }
    }

    public function test_validator_rejects_redos_patterns_backreferences_and_pcre_recursion(): void
    {
        $validator = new ImportTransformValidator;

        $safePatterns = [
            '/[^A-Za-z0-9]/',
            '/^(?:USD\s+)?(\d+(?:\.\d{2})?)$/',
            '/^(\d{4})-(\d{2})-(\d{2})$/',
            '/^(?i)inv[-_]\d+$/',
            '(\p{Sc}+\s*)u',
        ];

        foreach ($safePatterns as $safe) {
            $validated = $validator->validate([
                'code' => [['type' => 'regex_replace', 'params' => ['pattern' => $safe, 'replacement' => '']]],
            ], ['code']);
            $this->assertSame($safe, $validated['code'][0]['params']['pattern']);
        }

        $unsafePatterns = [
            '/^(a+)+$/',
            '/^([a-z]+)*$/',
            '/^(a?)+$/',
            '/^((a|b)+)+$/',
            '/(.*a){10}/',
            '/([a-z]+)\1/',
            '/(foo)\g{1}/',
            '/(?<name>a)\k<name>/',
            '/(?P<tag>a)(?P=tag)/',
            '/(?R)/',
            '/a(?0)b/',
            '/(?&sub)(?(DEFINE)(?<sub >a))/',
            '/(?C1)abc/',
            '/(*FAIL)abc/',
        ];

        foreach ($unsafePatterns as $unsafe) {
            try {
                $validator->validate([
                    'code' => [['type' => 'regex_replace', 'params' => ['pattern' => $unsafe, 'replacement' => '']]],
                ], ['code']);
                $this->fail("Expected unsafe regex pattern [{$unsafe}] to be rejected.");
            } catch (InvalidImportTransformException $e) {
                $this->assertSame(ImportTransformType::RegexReplace->value, $e->transformType);
            }
        }
    }

    public function test_pipeline_enforces_backtrack_limit_and_disables_failing_regex_rule_across_rows(): void
    {
        $pipeline = new ImportTransformPipeline;
        $initialLimit = ini_get('pcre.backtrack_limit');
        $disabledPatterns = [];
        $pattern = '/^(a|aa)+$/';

        // Trigger backtracking limit on row 0, then verify subsequent rows short-circuit immediately.
        $evil = str_repeat('a', 32).'!';

        $first = $pipeline->applyRow(
            ['code' => $evil],
            ['code' => [ImportTransform::regexReplace($pattern, '')]],
            disabledRegexPatterns: $disabledPatterns,
        );

        $this->assertArrayHasKey('code', $first['errors']);
        $this->assertArrayHasKey($pattern, $disabledPatterns);
        $this->assertSame($initialLimit, ini_get('pcre.backtrack_limit'));

        $started = hrtime(true);

        for ($i = 0; $i < 100; $i++) {
            $next = $pipeline->applyRow(
                ['code' => $evil],
                ['code' => [ImportTransform::regexReplace($pattern, '')]],
                disabledRegexPatterns: $disabledPatterns,
            );
            $this->assertArrayHasKey('code', $next['errors']);
            $this->assertStringContainsString('disabled', $next['errors']['code'][0]);
        }

        $elapsedMs = (hrtime(true) - $started) / 1_000_000;
        $this->assertLessThan(250.0, $elapsedMs);
    }
}
