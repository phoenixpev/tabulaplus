<?php

declare(strict_types=1);

namespace Tabula\Tests\Unit\Ai;

use PHPUnit\Framework\Attributes\DataProvider;
use Tabula\Ai\DTO\PromptAmountThreshold;
use Tabula\Ai\Triage\AiApprovalPromptThresholdParser;
use Tabula\Tests\TestCase;

final class AiApprovalPromptThresholdParserTest extends TestCase
{
    #[DataProvider('validPromptProvider')]
    public function test_parses_numeric_amount_and_currency_thresholds(
        ?string $prompt,
        string $expectedOperator,
        float $expectedAmount,
        ?string $expectedCurrency,
    ): void {
        $parser = new AiApprovalPromptThresholdParser;
        $result = $parser->parse($prompt);

        $this->assertInstanceOf(PromptAmountThreshold::class, $result);
        $this->assertSame($expectedOperator, $result->operator);
        $this->assertEqualsWithDelta($expectedAmount, $result->amountMajor, 0.0001);
        $this->assertSame($expectedCurrency, $result->currencyHint);
    }

    /**
     * @return array<string, array{0: ?string, 1: string, 2: float, 3: ?string}>
     */
    public static function validPromptProvider(): array
    {
        return [
            'over dollar k' => ['Summarize my overdue approvals over $10k', 'gt', 10000.0, 'USD'],
            'above euro formatted' => ['Show approvals above €25,000', 'gt', 25000.0, 'EUR'],
            'gte bare number' => ['Filter >= 5000', 'gte', 5000.0, null],
            'under dollar decimal k' => ['approvals under $1.5k', 'lt', 1500.0, 'USD'],
            'at least gbp' => ['at least £2,500 waiting on me', 'gte', 2500.0, 'GBP'],
            'at most trailing currency' => ['at most 500 EUR', 'lte', 500.0, 'EUR'],
            'lte bare' => ['<= 1000', 'lte', 1000.0, null],
            'greater than millions' => ['greater than 2.5m USD', 'gt', 2500000.0, 'USD'],
            'prefix iso currency' => ['above EUR 5k', 'gt', 5000.0, 'EUR'],
            'suffix plus' => ['Show $10k+ pending approvals', 'gte', 10000.0, 'USD'],
            'ignores time before amount' => ['Summarize approvals due within 24h over $10k in Stage 2', 'gt', 10000.0, 'USD'],
            'below jpy' => ['below ¥50,000', 'lt', 50000.0, 'JPY'],
        ];
    }

    #[DataProvider('ignoredPromptProvider')]
    public function test_ignores_non_amount_numbers_empty_and_malformed_inputs(?string $prompt): void
    {
        $parser = new AiApprovalPromptThresholdParser;

        $this->assertNull($parser->parse($prompt));
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function ignoredPromptProvider(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'whitespace' => ['   '],
            'stage number' => ['Show bottlenecks in Stage 2'],
            'hours compact' => ['Summarize approvals over 24h'],
            'hours spaced' => ['Items overdue more than 48 hours'],
            'days' => ['Items pending over 7 days'],
            'counts' => ['Stages with more than 5 approvals'],
            'percent' => ['Over 50% of budget'],
            'overflow' => ['over 1e999'],
            'huge overflow' => ['over $999999999999999'],
            'malformed number' => ['over $NaN'],
            'zero' => ['over $0'],
        ];
    }

    public function test_matches_amount_and_currency_accurately(): void
    {
        $gtUsd = new PromptAmountThreshold('gt', 10000.0, 'USD');
        $this->assertFalse($gtUsd->matches(10000.0, 'USD'));
        $this->assertTrue($gtUsd->matches(10000.01, 'USD'));
        $this->assertFalse($gtUsd->matches(15000.0, 'EUR'));
        $this->assertTrue($gtUsd->matches(15000.0, null));

        $gteAny = new PromptAmountThreshold('gte', 5000.0, null);
        $this->assertTrue($gteAny->matches(5000.0, 'EUR'));
        $this->assertFalse($gteAny->matches(4999.99, 'USD'));

        $lte = new PromptAmountThreshold('lte', 1500.0, 'USD');
        $this->assertTrue($lte->matches(1500.0, 'usd'));
        $this->assertFalse($lte->matches(1500.01, 'USD'));

        $lt = new PromptAmountThreshold('lt', 1500.0, 'USD');
        $this->assertFalse($lt->matches(1500.0, 'USD'));
        $this->assertTrue($lt->matches(1499.99, 'USD'));
    }
}
