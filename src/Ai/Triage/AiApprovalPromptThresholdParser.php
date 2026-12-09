<?php

declare(strict_types=1);

namespace Tabula\Ai\Triage;

use Tabula\Ai\DTO\PromptAmountThreshold;

/**
 * Deterministic PHP regex parser extracting explicit numeric/currency thresholds from triage prompts without LLM SQL.
 */
final class AiApprovalPromptThresholdParser
{
    private const float MAX_AMOUNT = 1_000_000_000_000.0;

    /** @var array<string, string> */
    private const array SYMBOL_CURRENCY_MAP = [
        '$' => 'USD',
        '€' => 'EUR',
        '£' => 'GBP',
        '¥' => 'JPY',
    ];

    /** @var array<string, float> */
    private const array SCALE_MULTIPLIERS = [
        'k' => 1_000.0,
        'm' => 1_000_000.0,
        'b' => 1_000_000_000.0,
    ];

    private const string NON_AMOUNT_UNIT_LOOKAHEAD = '(?!\s*(?:h|hr|hrs|hours?|d|days?|w|wk|wks|weeks?|mo|months?|y|yr|yrs|years?|s|secs?|seconds?|mins?|minutes?|%|percent|items?|rows?|approvals?|records?|stages?|steps?|votes?|users?|times?)\b)';

    public function parse(?string $prompt): ?PromptAmountThreshold
    {
        if ($prompt === null) {
            return null;
        }

        $trimmed = trim($prompt);

        if ($trimmed === '') {
            return null;
        }

        $prefixPattern = '/'
            .'(?P<op>>=|<=|>|<|\bat\s+least\b|\bat\s+most\b|\bno\s+less\s+than\b|\bno\s+more\s+than\b|\bmore\s+than\b|\bgreater\s+than\b|\bless\s+than\b|\bfewer\s+than\b|\bhigher\s+than\b|\blower\s+than\b|\bminimum\b|\bmaximum\b|\bmin\b|\bmax\b|\bover\b|\babove\b|\bunder\b|\bbelow\b|\bexceeding\b|\bexceeds\b)'
            .'\s*'
            .'(?P<prefix_curr>[$€£¥]|\b(?:USD|EUR|GBP|JPY|CHF|CAD|AUD)\b)?'
            .'\s*'
            .'(?P<num>\d{1,3}(?:,\d{3})+|\d+)(?:\.(?P<frac>\d{1,4}))?'
            .'(?P<scale>[kmbKMB])?'
            .'(?![A-Za-z0-9%])'
            .'(?:\s*(?P<suffix_curr>\b(?:USD|EUR|GBP|JPY|CHF|CAD|AUD)\b))?'
            .self::NON_AMOUNT_UNIT_LOOKAHEAD
            .'/iu';

        if (preg_match_all($prefixPattern, $trimmed, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $parsed = $this->buildThreshold(
                    rawOperator: (string) ($match['op'] ?? ''),
                    rawNumber: (string) ($match['num'] ?? ''),
                    rawFraction: (string) ($match['frac'] ?? ''),
                    rawScale: (string) ($match['scale'] ?? ''),
                    prefixCurrency: (string) ($match['prefix_curr'] ?? ''),
                    suffixCurrency: (string) ($match['suffix_curr'] ?? ''),
                );

                if ($parsed !== null) {
                    return $parsed;
                }
            }
        }

        $suffixPattern = '/'
            .'(?P<prefix_curr>[$€£¥]|\b(?:USD|EUR|GBP|JPY|CHF|CAD|AUD)\b)\s*'
            .'(?P<num>\d{1,3}(?:,\d{3})+|\d+)(?:\.(?P<frac>\d{1,4}))?'
            .'(?P<scale>[kmbKMB])?'
            .'(?![A-Za-z0-9%])'
            .'\s*(?P<suffix_op>\+|\bor\s+more\b|\bor\s+above\b|\bor\s+less\b|\bor\s+below\b)'
            .'/iu';

        if (preg_match_all($suffixPattern, $trimmed, $suffixMatches, PREG_SET_ORDER) > 0) {
            foreach ($suffixMatches as $match) {
                $parsed = $this->buildThreshold(
                    rawOperator: (string) ($match['suffix_op'] ?? ''),
                    rawNumber: (string) ($match['num'] ?? ''),
                    rawFraction: (string) ($match['frac'] ?? ''),
                    rawScale: (string) ($match['scale'] ?? ''),
                    prefixCurrency: (string) ($match['prefix_curr'] ?? ''),
                    suffixCurrency: '',
                );

                if ($parsed !== null) {
                    return $parsed;
                }
            }
        }

        return null;
    }

    private function buildThreshold(
        string $rawOperator,
        string $rawNumber,
        string $rawFraction,
        string $rawScale,
        string $prefixCurrency,
        string $suffixCurrency,
    ): ?PromptAmountThreshold {
        $operator = $this->normalizeOperator($rawOperator);

        if ($operator === null) {
            return null;
        }

        $digits = str_replace(',', '', $rawNumber);

        if ($digits === '' || ! ctype_digit($digits)) {
            return null;
        }

        $numericString = $rawFraction !== '' ? "{$digits}.{$rawFraction}" : $digits;
        $amount = (float) $numericString;

        if (! is_finite($amount) || $amount <= 0.0) {
            return null;
        }

        $scaleKey = strtolower($rawScale);

        if ($scaleKey !== '' && isset(self::SCALE_MULTIPLIERS[$scaleKey])) {
            $amount *= self::SCALE_MULTIPLIERS[$scaleKey];
        }

        if (! is_finite($amount) || $amount <= 0.0 || $amount > self::MAX_AMOUNT) {
            return null;
        }

        $currencyHint = $this->normalizeCurrency($prefixCurrency !== '' ? $prefixCurrency : $suffixCurrency);

        return new PromptAmountThreshold(
            operator: $operator,
            amountMajor: round($amount, 4),
            currencyHint: $currencyHint,
        );
    }

    /**
     * @return 'gte'|'gt'|'lte'|'lt'|null
     */
    private function normalizeOperator(string $raw): ?string
    {
        $normalized = strtolower((string) preg_replace('/\s+/', ' ', trim($raw)));

        return match ($normalized) {
            '>=', 'at least', 'no less than', 'minimum', 'min', '+', 'or more', 'or above' => 'gte',
            '>', 'over', 'above', 'more than', 'greater than', 'higher than', 'exceeding', 'exceeds' => 'gt',
            '<=', 'at most', 'no more than', 'maximum', 'max', 'or less', 'or below' => 'lte',
            '<', 'under', 'below', 'less than', 'fewer than', 'lower than' => 'lt',
            default => null,
        };
    }

    private function normalizeCurrency(string $raw): ?string
    {
        $trimmed = trim($raw);

        if ($trimmed === '') {
            return null;
        }

        if (isset(self::SYMBOL_CURRENCY_MAP[$trimmed])) {
            return self::SYMBOL_CURRENCY_MAP[$trimmed];
        }

        $upper = strtoupper($trimmed);

        return preg_match('/^[A-Z]{3,6}$/', $upper) === 1 ? $upper : null;
    }
}
